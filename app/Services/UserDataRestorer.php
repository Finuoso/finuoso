<?php

namespace App\Services;

use App\Dashboard\WidgetRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\GivingCauseKind;
use App\Enums\GivingLineSource;
use App\Enums\GivingPoolSource;
use App\Enums\RemoteTransactionState;
use App\Models\Transaction;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\CategoryMatcher;
use App\Support\ImportLayoutSignature;
use App\Support\RowQuota;
use App\Support\UserDataLimits;
use App\Support\UserDataManifest;
use App\Support\UserDataRestoreRefs;
use App\Support\UserDataRestoreRefused;
use App\Support\UserDataSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use JsonException;
use LogicException;
use Throwable;

/**
 * Rebuilds an account from its JSON export (`UserDataExportService::json()`):
 * the restore rule in `docs/user-accounts.md`.
 *
 * - **Into an empty account only.** Merging would need its own conflict rule
 *   for every section, and every real reason to restore (changing instance,
 *   rebuilding after a deletion) lands in an empty account anyway.
 * - **The manifest reads the file back.** Each section's declaration turns a
 *   row into columns (`UserDataSection::attributes()`), so the export and the
 *   restore cannot disagree about a column.
 * - **Older files restore into newer apps.** A missing section is empty and a
 *   missing field is the column's default; a newer format is refused.
 * - **All or nothing.** One transaction, and every row is walked through the
 *   same code with stand-in ids before it begins, so a broken file is refused
 *   before anything is written.
 */
class UserDataRestorer
{
    /**
     * What a new account gains before anyone has entered anything (a settings
     * row, the default dashboard, a prompt shown on first sign-in). These never
     * make an account "not empty", and a restore replaces them with the file's.
     */
    public const REPLACED = ['settings', 'tools', 'dashboard-widgets', 'suggestion-history', 'prompt-history'];

    /**
     * Answers to the questions asked of any account, a new one included. One
     * press of *Don't ask* writes the row and nothing removes it, so it never
     * makes an account "not empty" either. The file's answers replace it, and a
     * file without any (every export from before 0.5) leaves it alone.
     */
    public const REPLACED_WHEN_IN_FILE = ['situation'];

    /**
     * What a bank connection leaves behind. The consents outlive it as a record,
     * and the other two exist only under a connection, so a live connection is
     * the one bank thing that makes an account "not empty".
     */
    private const FOLLOWS_BANK_CONNECTION = ['bank-accounts', 'bank-transactions', 'bank-consents'];

    /**
     * Sections a restore never writes, and why, as the preview says it.
     */
    public const SKIPPED = [
        'profile' => 'This account keeps its own name and email address, and its own password and two-factor settings.',
        'linked-sign-in-methods' => 'Link Google again under Settings → Security. A sign-in link is only ever made by signing in.',
        'bank-connections' => 'Reconnect your bank from the Accounts page. The file holds no bank credentials, by design.',
        'bank-accounts' => 'They come back when you reconnect your bank.',
        'bank-transactions' => 'Your bank sends them again when you reconnect. The transactions they became are restored with your ledger.',
        'bank-consents' => 'You agree to the bank sync terms again when you reconnect.',
    ];

    /**
     * Sections written a chunk at a time (see `writeInBulk()`). Only models
     * whose hooks the bulk writer reproduces may be listed here.
     */
    private const IN_BULK = ['transactions', 'tracking-entries'];

    /** Rows per insert: well inside SQLite's and MySQL's placeholder limits. */
    private const CHUNK = 200;

    /** @var array<string, bool> section => whether its table carries user_id (budget items and splits are scoped through their parent) */
    private array $owned = [];

    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly WidgetRegistry $widgets,
    ) {}

    /**
     * Parse and check a file's envelope. Everything else about it is checked
     * by `preview()` and again by `restore()`.
     *
     * @return array{format: string, format_version: int, data: array<string, list<array<string, mixed>>>}
     *
     * @throws UserDataRestoreRefused
     */
    public function read(string $contents): array
    {
        try {
            $file = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UserDataRestoreRefused('That file is not a Finuoso export. Choose the JSON file from Settings → Your data, not the spreadsheets.');
        }

        if (! is_array($file) || ($file['format'] ?? null) !== 'finuoso-export') {
            throw new UserDataRestoreRefused('That file is not a Finuoso export. Choose the JSON file from Settings → Your data, not the spreadsheets.');
        }

        $version = $file['format_version'] ?? null;

        if (! is_int($version) || $version < 1) {
            throw new UserDataRestoreRefused('That export does not say which format it is in, so it cannot be read safely.');
        }

        if ($version > UserDataExportService::FORMAT_VERSION) {
            throw new UserDataRestoreRefused(sprintf(
                'That export was made by a newer version of Finuoso (format %d), and this one reads up to format %d. Upgrade this install first.',
                $version,
                UserDataExportService::FORMAT_VERSION,
            ));
        }

        $file = $this->upgrade($this->envelope($file));

        if (! is_array($file['data'] ?? null)) {
            throw new UserDataRestoreRefused('That export holds no records.');
        }

        foreach ($file['data'] as $section => $rows) {
            if (! is_string($section) || ! is_array($rows) || ! array_is_list($rows)) {
                throw new UserDataRestoreRefused('That export is damaged: its records are not in the shape Finuoso writes.');
            }

            $seen = [];

            foreach ($rows as $row) {
                if (! is_array($row) || ! is_string($row['ref'] ?? null) || isset($seen[$row['ref']])) {
                    throw new UserDataRestoreRefused("That export is damaged: a record in its {$section} has no ref of its own.");
                }

                $seen[$row['ref']] = true;
            }
        }

        return $file;
    }

    /**
     * Why this account cannot take a restore, or null when it can.
     */
    public function blockedBecause(User $user): ?string
    {
        $holding = [];
        $never = [
            'profile', 'linked-sign-in-methods',
            ...self::REPLACED, ...self::REPLACED_WHEN_IN_FILE, ...self::FOLLOWS_BANK_CONNECTION,
        ];

        foreach (UserDataManifest::sections($user) as $name => $section) {
            if (in_array($name, $never, true)) {
                continue;
            }

            // A disconnected connection is never drawn, synced or reconnected,
            // and its owner cannot delete the row, so it blocks nothing.
            $holds = (clone $section->query)->when(
                $name === 'bank-connections',
                fn ($query) => $query->where('status', '!=', BankConnectionStatus::Disconnected),
            )->exists();

            if ($holds) {
                $holding[] = self::label($name);
            }
        }

        if ($holding === []) {
            return null;
        }

        $named = count($holding) > 3
            ? implode(', ', array_slice($holding, 0, 3)).' and more'
            : collect($holding)->join(', ', ' and ');

        return "A restore only goes into an empty account, so nothing already here is overwritten or mixed in. This account already holds {$named}.";
    }

    /**
     * What a restore of this file would do, for the reader to confirm. Walks
     * every row through the restore's own code first, so a file that would
     * fail is refused here rather than after the confirm.
     *
     * @return array{
     *     exported_at: ?string, version: ?string, newer_app: bool, blocked: ?string,
     *     restoring: array<string, int>, skipped: array<string, array{count: int, reason: string}>,
     *     held: int, unknown: list<string>, notes: list<string>
     * }
     *
     * @throws UserDataRestoreRefused
     */
    public function preview(User $user, array $file): array
    {
        $sections = UserDataManifest::sections($user);
        $data = $file['data'];
        $this->check($sections, $data);

        // In the manifest's order, which is how the app presents them, rather
        // than the order they are written in.
        $restoring = [];
        foreach (array_diff(array_keys($sections), array_keys(self::SKIPPED)) as $name) {
            if (($data[$name] ?? []) !== []) {
                $restoring[$name] = count($data[$name]);
            }
        }

        $skipped = [];
        foreach (self::SKIPPED as $name => $reason) {
            if (($data[$name] ?? []) !== []) {
                $skipped[$name] = ['count' => count($data[$name]), 'reason' => $reason];
            }
        }

        $version = is_string($file['version'] ?? null) ? $file['version'] : null;

        return [
            'exported_at' => is_string($file['exported_at'] ?? null) ? $file['exported_at'] : null,
            'version' => $version,
            'newer_app' => $version !== null && version_compare($version, (string) config('finuoso.about.version'), '>'),
            'blocked' => $this->blockedBecause($user),
            'restoring' => $restoring,
            'skipped' => $skipped,
            'held' => collect($data['bank-transactions'] ?? [])
                ->where('state', RemoteTransactionState::Held->value)
                ->count(),
            'unknown' => array_values(array_diff(array_keys($data), array_keys($sections))),
            'notes' => $this->notes($data),
        ];
    }

    /**
     * Rebuild the account. Returns how many records each section wrote.
     *
     * @return array<string, int>
     *
     * @throws UserDataRestoreRefused
     */
    public function restore(User $user, array $file): array
    {
        if ($why = $this->blockedBecause($user)) {
            throw new UserDataRestoreRefused($why);
        }

        // No separate check() pass here, unlike the preview: the transaction
        // already makes a failure all or nothing, and each row reports its own
        // ref as it is written. Walking a large ledger twice cost a third of
        // the restore's time.
        $sections = UserDataManifest::sections($user);
        $data = $file['data'];
        unset($file); // so a built row's original can be let go as it is built
        $counts = [];

        try {
            // Before the transaction, because this is nearly all of the work:
            // SQLite has one writer, so every second spent inside it is a second
            // in which nobody else's page can save its session.
            $built = [];
            foreach (self::IN_BULK as $name) {
                $built[$name] = $this->buildInBulk($user, $name, $sections[$name], $data);
            }
            foreach (array_keys($built, [], true) as $name) {
                unset($built[$name], $data[$name]);
            }

            DB::transaction(function () use ($user, $sections, $data, $built, &$counts) {
                // The lock, then the emptiness check again behind it: a second
                // press of Restore waits here until the first has committed, and
                // then finds the account full. A write that changes nothing
                // rather than lockForUpdate(), which SQLite does not have.
                User::query()->whereKey($user->id)->toBase()->update(['updated_at' => DB::raw('updated_at')]);

                if ($why = $this->blockedBecause($user)) {
                    throw new UserDataRestoreRefused($why);
                }

                $replaced = array_filter(self::REPLACED_WHEN_IN_FILE, fn (string $name) => ($data[$name] ?? []) !== []);
                foreach ([...self::REPLACED, ...$replaced] as $name) {
                    (clone $sections[$name]->query)->delete();
                }

                $this->ensureRoom($user, $sections, $data);

                $refs = new UserDataRestoreRefs;
                $pending = [];

                foreach ($this->order($sections) as $name) {
                    $section = $sections[$name];
                    $rows = $data[$name] ?? [];

                    if ($rows === []) {
                        continue;
                    }

                    $written = in_array($name, self::IN_BULK, true)
                        ? $this->writeInBulk($user, $section, $rows, $built[$name], $refs)
                        : $this->writeOneByOne($user, $name, $section, $rows, $refs);

                    $selfRefs = $section->selfRefs();

                    foreach ($written as [$row, $id]) {
                        $refs->register($name, $row['ref'], $id);

                        foreach ($selfRefs as $column => $field) {
                            if (($row[$field] ?? null) !== null) {
                                $pending[] = [$section, $id, $column, $row[$field]];
                            }
                        }
                    }

                    if ($written !== []) {
                        $counts[$name] = count($written);
                    }
                }

                // Each transfer leg names the other, so neither could be
                // written with its peer's id. Without hooks: the fingerprint
                // hashes date, amount and payee, and a peer is none of those.
                foreach ($pending as [$section, $id, $column, $ref]) {
                    $section->query->getModel()->newQueryWithoutScopes()
                        ->whereKey($id)
                        ->update([$column => $refs->id($section->name, $ref)]);
                }
            });
        } catch (UserDataRestoreRefused $e) {
            throw $e;
        } catch (ValidationException $e) {
            // The row-quota rule's refusal, already worded for the reader.
            throw new UserDataRestoreRefused(collect($e->errors())->flatten()->first());
        } catch (Throwable $e) {
            report($e);

            throw new UserDataRestoreRefused('The file could not be restored, and nothing was changed. It may have been edited by hand since it was exported.', previous: $e);
        }

        app(GuidanceEvaluator::class)->forgetById($user->id);

        return $counts;
    }

    /**
     * The order sections are written in: every section after the sections it
     * points at, otherwise as the manifest lists them.
     *
     * @param  array<string, UserDataSection>  $sections
     * @return list<string>
     */
    public function order(array $sections): array
    {
        $names = array_values(array_diff(array_keys($sections), array_keys(self::SKIPPED)));
        $after = [];

        foreach ($names as $name) {
            $points = $sections[$name]->pointsAt();

            if ($into = array_intersect($points, array_keys(self::SKIPPED))) {
                throw new LogicException("Restored section {$name} points into skipped ".implode(', ', $into).'.');
            }

            $after[$name] = $points;
        }

        $ordered = [];

        while (count($ordered) < count($names)) {
            $progress = false;

            foreach ($names as $name) {
                if (! in_array($name, $ordered, true) && array_diff($after[$name], $ordered) === []) {
                    $ordered[] = $name;
                    $progress = true;
                }
            }

            if (! $progress) {
                throw new LogicException('The export sections point at each other in a circle: '.implode(', ', array_diff($names, $ordered)).'.');
            }
        }

        return $ordered;
    }

    /**
     * `bank-transactions` → "bank transactions".
     */
    public static function label(string $section): string
    {
        return str_replace('-', ' ', $section);
    }

    /**
     * The two facts about the file itself, dropped when they are not what the
     * app writes. Neither is a record, so a damaged one is no reason to refuse
     * the rest: the review just does not say when, or from which version.
     */
    private function envelope(array $file): array
    {
        $exported = $file['exported_at'] ?? null;

        if (! is_string($exported) || date_create($exported) === false) {
            $file['exported_at'] = null;
        }

        if (preg_match('/^\d+\.\d+\.\d+/', is_string($file['version'] ?? null) ? $file['version'] : '') !== 1) {
            $file['version'] = null;
        }

        return $file;
    }

    /**
     * What an older file needs to restore as its account would stand today.
     *
     * Most change since v0.3.3 only added a section or a field, which the
     * missing-means-default rule reads. The rest had a migration that rewrote
     * existing rows rather than taking a column default, so a file from before
     * it must be rewritten the same way. Two reached version 1, each keyed on
     * what marks a file as older: a section it lacks, or failing that the app
     * version it records. A change of this kind bumps FORMAT_VERSION instead,
     * and keys its shim on that, as version 2's does.
     */
    private function upgrade(array $file): array
    {
        if (! is_array($file['data'] ?? null)) {
            return $file;
        }

        $data = &$file['data'];
        $made = is_string($file['version'] ?? null) ? $file['version'] : null;

        // Before 0.4.0 there were no optional tools, and
        // 2026_11_28_000002_create_user_modules_table gave every account that
        // existed both insurance tools. Every later export has the section,
        // even empty, so its absence is exact.
        if (! array_key_exists('tools', $data)) {
            $since = is_string($file['exported_at'] ?? null) ? $file['exported_at'] : now()->toIso8601String();
            $data['tools'] = [
                ['ref' => 'tool-1', 'module' => 'life-insurance', 'enabled_at' => $since],
                ['ref' => 'tool-2', 'module' => 'health-insurance', 'enabled_at' => $since],
            ];
        }

        // Before 0.4.2 a comparison's tax rates defaulted to 0, and
        // 2026_12_15_000004_make_health_tax_rates_nullable read both at 0 as
        // never answered, so they become null as that migration made them.
        if ($made !== null && version_compare($made, '0.4.2', '<') && is_array($data['health-comparisons'] ?? null)) {
            foreach ($data['health-comparisons'] as &$comparison) {
                if (is_array($comparison)
                    && (float) ($comparison['federal_rate_pct'] ?? 1) === 0.0
                    && (float) ($comparison['state_rate_pct'] ?? 1) === 0.0) {
                    $comparison['federal_rate_pct'] = null;
                    $comparison['state_rate_pct'] = null;
                }
            }
            unset($comparison);
        }

        if ($file['format_version'] < 2) {
            $this->upgradeGiving($data);
        }

        unset($data);

        return $file;
    }

    /**
     * What version 2 changed, as 2026_12_30_000001_create_giving_plan_lines_table
     * and 2026_12_30_000002_fold_worship_into_charity_on_giving_causes did it: a
     * plan's one budget line became a row of its own with that year's causes on
     * it, and a place of worship became a charity.
     *
     * @param  array<string, mixed>  $data
     */
    private function upgradeGiving(array &$data): void
    {
        $lineByYear = [];
        foreach (is_array($data['giving-plans'] ?? null) ? $data['giving-plans'] : [] as $i => $plan) {
            if (! is_array($plan) || ! is_string($plan['category'] ?? null)) {
                continue;
            }

            $offBudget = ($plan['pool_source'] ?? null) === GivingPoolSource::Budget->value;
            $lineByYear[(int) ($plan['year'] ?? 0)] = $plan['category'];
            $data['giving-plan-lines'][] = [
                'ref' => 'giving-plan-line-'.($i + 1),
                'giving_plan' => $plan['ref'] ?? null,
                'category' => $plan['category'],
                'source' => ($offBudget ? GivingLineSource::Budget : GivingLineSource::Rest)->value,
                'pct' => null,
                'amount' => $offBudget ? ($plan['pool_amount'] ?? null) : null,
            ];
        }

        foreach (['giving-allocations', 'giving-causes'] as $section) {
            foreach (is_array($data[$section] ?? null) ? $data[$section] : [] as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ($section === 'giving-allocations') {
                    $data[$section][$i]['category'] = $lineByYear[(int) ($row['year'] ?? 0)] ?? null;
                } elseif (($row['kind'] ?? null) === 'worship') {
                    $data[$section][$i]['kind'] = GivingCauseKind::Charity->value;
                }
            }
        }
    }

    /**
     * Every restorable row, through the restore's own code, with stand-in ids,
     * onto an unsaved model so the casts check each value. Nothing is written.
     *
     * @param  array<string, UserDataSection>  $sections
     *
     * @throws UserDataRestoreRefused
     */
    private function check(array $sections, array $data): void
    {
        $restorable = array_intersect_key($data, array_flip($this->order($sections)));
        $refs = UserDataRestoreRefs::checking($restorable);

        foreach ($restorable as $name => $rows) {
            $model = $sections[$name]->query->getModel();

            foreach ($rows as $row) {
                $this->guard($name, $row, function () use ($name, $sections, $row, $refs, $model) {
                    $attributes = $this->attributesFor($name, $sections[$name], $row, $refs);

                    if ($attributes !== null) {
                        $model->newInstance()->forceFill($attributes);
                    }
                });
            }
        }
    }

    /**
     * One record at a time through Eloquent, so every hook a model has runs.
     *
     * @return list<array{0: array<string, mixed>, 1: int}> each row written, with its new id
     */
    private function writeOneByOne(User $user, string $name, UserDataSection $section, array $rows, UserDataRestoreRefs $refs): array
    {
        $model = $section->query->getModel();
        $written = [];

        foreach ($rows as $row) {
            $id = $this->guard($name, $row, function () use ($user, $name, $section, $row, $refs, $model) {
                $attributes = $this->attributesFor($name, $section, $row, $refs);

                if ($attributes === null) {
                    return null;
                }

                if ($this->owned($section)) {
                    $attributes['user_id'] = $user->id;
                }

                $record = $model->newInstance()->forceFill($attributes);
                $record->save();

                return $record->getKey();
            }, report: true);

            if ($id !== null) {
                $written[] = [$row, $id];
            }
        }

        return $written;
    }

    /**
     * The two tables a long-kept account holds thousands of rows in, built here
     * and written a chunk per statement by `writeInBulk()`: one at a time,
     * twenty thousand transactions took longer than PHP's execution limit
     * allows a request.
     *
     * Each row is still built through the model, so the casts turn every value
     * into what Eloquent would store, and the fingerprint is settled through
     * the same method the saving hook calls. The records it points at do not
     * exist yet, so its foreign keys are stand-ins that `writeInBulk()`
     * replaces; the fingerprint hashes none of them.
     *
     * A multi-row insert needs every row to name the same columns; an export's
     * always do, and a row that differs (a hand-edited file) just starts the
     * next chunk. A long ledger is held once, not twice: the names are kept once
     * a chunk, and each row in `$data` is cut down to its refs as it is built.
     *
     * @return list<array{columns: list<string>, rows: string}> in file order
     */
    private function buildInBulk(User $user, string $name, UserDataSection $section, array &$data): array
    {
        $model = $section->query->getModel();
        $pointers = array_flip(['ref', ...array_map(UserDataSection::refName(...), array_keys($section->refs))]);
        $refs = UserDataRestoreRefs::checking(array_intersect_key($data, array_flip($section->pointsAt())));
        $chunks = [];
        $columns = [];
        $rows = [];

        // Packed as a string: 200 rows held as arrays take several times what
        // they do written down, and a long ledger is a hundred such chunks.
        $close = function () use (&$chunks, &$columns, &$rows) {
            if ($rows !== []) {
                $chunks[] = ['columns' => $columns, 'rows' => serialize($rows)];
                $rows = [];
            }
        };

        foreach (array_keys($data[$name] ?? []) as $n) {
            $row = $data[$name][$n];
            $data[$name][$n] = array_intersect_key($row, $pointers);

            $record = $this->guard($name, $row, function () use ($user, $name, $section, $row, $refs, $model) {
                $record = $model->newInstance()->forceFill([
                    ...$this->attributesFor($name, $section, $row, $refs),
                    'user_id' => $user->id,
                ]);

                if ($record instanceof Transaction) {
                    $record->settleFingerprint();
                }

                $record->updateTimestamps();

                return $record->getAttributes();
            }, report: true);

            if (count($rows) === self::CHUNK || $columns !== array_keys($record)) {
                $close();
                $columns = array_keys($record);
            }

            $rows[] = array_values($record);
        }

        $close();

        return $chunks;
    }

    /**
     * Writes what `buildInBulk()` built, with the real foreign keys, and counts
     * it against the row quota as each row's creating hook would have.
     *
     * New ids are read back in insertion order, which is safe because the
     * restore refused unless these sections were empty, and it is checked: a
     * count that does not match refuses the restore rather than joining a row
     * to the wrong record.
     *
     * @param  list<array{columns: list<string>, rows: string}>  $chunks
     * @return list<array{0: array<string, mixed>, 1: int}> each row written, with its new id
     */
    private function writeInBulk(User $user, UserDataSection $section, array $rows, array $chunks, UserDataRestoreRefs $refs): array
    {
        $model = $section->query->getModel();
        $n = 0;

        foreach ($chunks as ['columns' => $columns, 'rows' => $packed]) {
            $built = unserialize($packed, ['allowed_classes' => false]);
            $at = array_flip($columns);
            $bindings = [];

            foreach ($built as $values) {
                foreach ($section->foreignKeys($rows[$n++], $refs) as $column => $id) {
                    $values[$at[$column]] = $id;
                }

                array_push($bindings, ...$values);
            }

            // The statement the query builder would write, from the first row
            // alone: it otherwise walks and flattens every row again.
            $query = $model->newQueryWithoutScopes()->toBase();
            $sql = $query->getGrammar()->compileInsert($query, array_fill(0, count($built), array_combine($columns, $built[0])));
            $query->getConnection()->insert($sql, $bindings);
        }

        app(RowQuota::class)->record($model::class, $user->id, count($rows));

        // toBase(): Eloquent's pluck() builds a model per row to cast the key.
        $ids = $model->newQueryWithoutScopes()->toBase()->where('user_id', $user->id)->orderBy('id')->pluck('id')->all();

        if (count($ids) !== count($rows)) {
            throw new LogicException("Restored {$section->name} came back as ".count($ids).' rows, not '.count($rows).'.');
        }

        return array_map(null, $rows, $ids);
    }

    /**
     * Runs one row's work, turning whatever it throws into a refusal that names
     * the row. The quota's own refusal passes through, already worded.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guard(string $name, array $row, callable $work, bool $report = false): mixed
    {
        try {
            return $work();
        } catch (UserDataRestoreRefused|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($report) {
                report($e);
            }

            throw new UserDataRestoreRefused(sprintf(
                'The record %s in this file\'s %s holds something this version of Finuoso cannot restore, so nothing was restored.',
                $row['ref'],
                self::label($name),
            ), previous: $e);
        }
    }

    /**
     * One row as the columns to write, or null for a row this install has no
     * use for: a tool or a dashboard widget this version does not have, whose
     * row would only break the page that reads it (`WidgetRegistry::get()` is
     * an unguarded lookup).
     *
     * @return array<string, mixed>|null
     */
    private function attributesFor(string $name, UserDataSection $section, array $row, UserDataRestoreRefs $refs): ?array
    {
        $attributes = $section->attributes($row, $refs);

        if ($field = UserDataLimits::broken($name, $row)) {
            throw new UserDataRestoreRefused(sprintf(
                'The record %s in this file\'s %s has a %s outside what Finuoso allows, so nothing was restored.',
                $row['ref'],
                self::label($name),
                str_replace(['_pct', '_'], ['', ' '], $field),
            ));
        }

        return match ($name) {
            'tools' => is_string($attributes['module'] ?? null) && $this->modules->has($attributes['module']) ? $attributes : null,
            'dashboard-widgets' => in_array($attributes['type'] ?? null, $this->widgets->keys(), true) ? $attributes : null,
            // The two keys the export omits as derived, worked out the way their
            // own writers do (CategoryAlias::remember, ImportLayout::remember).
            'category-import-aliases' => $attributes + ['alias_key' => CategoryMatcher::normalize((string) ($attributes['alias'] ?? ''))],
            'import-layouts' => $attributes + ['signature' => ImportLayoutSignature::of(is_array($attributes['headers'] ?? null) ? $attributes['headers'] : [])],
            default => $attributes,
        };
    }

    /**
     * The row-quota rule, asked once per table for the whole file before the
     * first row is written; each row's creating hook then counts itself.
     *
     * @param  array<string, UserDataSection>  $sections
     */
    private function ensureRoom(User $user, array $sections, array $data): void
    {
        $quota = app(RowQuota::class);

        foreach ($this->order($sections) as $name) {
            $class = $sections[$name]->query->getModel()::class;

            if (($data[$name] ?? []) !== [] && method_exists($class, 'quotaQuery')) {
                $quota->ensureRoom($class, $user->id, count($data[$name]));
            }
        }
    }

    private function owned(UserDataSection $section): bool
    {
        return $this->owned[$section->name] ??= in_array('user_id', Schema::getColumnListing($section->table()), true);
    }

    /**
     * What the preview should mention that is not a whole section: rows this
     * install will leave out, and tools it has but does not offer.
     *
     * @return list<string>
     */
    private function notes(array $data): array
    {
        $notes = [];
        $tools = collect($data['tools'] ?? [])->pluck('module')->filter(fn ($m) => is_string($m));

        foreach ($tools->reject(fn ($m) => $this->modules->has($m)) as $module) {
            $notes[] = "The {$module} tool is left out: this version of Finuoso does not have it.";
        }

        foreach ($tools->filter(fn ($m) => $this->modules->has($m) && ! $this->modules->isOffered($m)) as $module) {
            $notes[] = 'The '.$this->modules->get($module)->label().' tool is restored, but this server does not offer it, so it stays hidden unless that changes.';
        }

        $widgets = collect($data['dashboard-widgets'] ?? [])
            ->reject(fn ($row) => in_array($row['type'] ?? null, $this->widgets->keys(), true))
            ->count();

        if ($widgets > 0) {
            $notes[] = trans_choice('{1} One dashboard card is left out: this version of Finuoso does not have that kind.|[2,*] :count dashboard cards are left out: this version of Finuoso does not have those kinds.', $widgets);
        }

        return $notes;
    }
}
