<?php

namespace App\Prompts;

use App\Support\CurrentUser;
use Illuminate\Contracts\Container\Container;

/**
 * Every sign-in prompt the app knows about. Adding one is a class in Library/
 * and a line in TYPES.
 */
class PromptRegistry
{
    /** @var array<string, class-string<Prompt>> */
    private const TYPES = [
        'welcome' => Library\WelcomePrompt::class,
        'month-review' => Library\MonthReviewPrompt::class,
    ];

    /** @var array<string, Prompt> */
    private array $resolved = [];

    public function __construct(private Container $container) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, self::TYPES);
    }

    public function get(string $key): Prompt
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, Prompt> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The prompts that may speak for this user, in priority order. keys()/get()/
     * all() stay complete for GuidanceRegistry::available()'s reason: an answer
     * posted from a page rendered before a tool was turned off must still resolve.
     *
     * @return array<string, Prompt>
     */
    public function available(): array
    {
        $accounts = CurrentUser::accountsEnabled();

        $prompts = array_filter($this->all(), fn (Prompt $prompt) => ($accounts || ! $prompt->requiresAccounts())
            && ($prompt->module() === null || CurrentUser::moduleEnabled($prompt->module())));

        uasort($prompts, fn (Prompt $a, Prompt $b) => $a->priority() <=> $b->priority());

        return $prompts;
    }
}
