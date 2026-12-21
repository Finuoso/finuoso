<?php

namespace App\Services;

use App\Dashboard\WidgetRegistry;
use App\Enums\RemoteTransactionState;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\CategoryMatcher;
use App\Support\ImportLayoutSignature;
use App\Support\RowQuota;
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

        $file = $this->upgrade($file);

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

        foreach (UserDataManifest::sections($user) as $name => $section) {
            if (in_array($name, self::REPLACED, true) || in_array($name, ['profile', 'linked-sign-in-methods'], true)) {
                continue;
            }

            if ((clone $section->query)->exists()) {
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

        $restoring = [];
        foreach ($this->order($sections) as $name) {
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

        $sections = UserDataManifest::sections($user);
        $data = $file['data'];
        $this->check($sections, $data);
        $counts = [];

        try {
            DB::transaction(function () use ($user, $sections, $data, &$counts) {
                foreach (self::REPLACED as $name) {
                    (clone $sections[$name]->query)->delete();
                }

                $this->ensureRoom($user, $sections, $data);

                $refs = new UserDataRestoreRefs;
                $pending = [];

                foreach ($this->order($sections) as $name) {
                    $section = $sections[$name];
                    $model = $section->query->getModel();

                    foreach ($data[$name] ?? [] as $row) {
                        $attributes = $this->attributesFor($name, $section, $row, $refs);

                        if ($attributes === null) {
                            continue;
                        }

                        if ($this->owned($section)) {
                            $attributes['user_id'] = $user->id;
                        }

                        $record = $model->newInstance();
                        $record->forceFill($attributes)->save();
                        $refs->register($name, $row['ref'], $record->getKey());
                        $counts[$name] = ($counts[$name] ?? 0) + 1;

                        foreach ($section->selfRefs() as $column => $field) {
                            if (($row[$field] ?? null) !== null) {
                                $pending[] = [$section, $record->getKey(), $column, $row[$field]];
                            }
                        }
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
     * Shims from each older format to the next, applied in turn. Version 1 is
     * the only format so far: every change since v0.3.3 added a section or a
     * field, which the missing-means-default rule already reads.
     */
    private function upgrade(array $file): array
    {
        return $file;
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
                try {
                    $attributes = $this->attributesFor($name, $sections[$name], $row, $refs);

                    if ($attributes !== null) {
                        $model->newInstance()->forceFill($attributes);
                    }
                } catch (UserDataRestoreRefused $e) {
                    throw $e;
                } catch (Throwable $e) {
                    throw new UserDataRestoreRefused(sprintf(
                        'The record %s in this file\'s %s holds a value this version of Finuoso cannot read, so nothing was restored.',
                        $row['ref'],
                        self::label($name),
                    ), previous: $e);
                }
            }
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
