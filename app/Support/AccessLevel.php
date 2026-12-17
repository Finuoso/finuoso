<?php

namespace App\Support;

/**
 * An AccountAccess answer: full, or read-only with the sentence a refused write
 * shows. The sentence belongs to whoever decided, because only they know why;
 * the app's own default never makes an account read-only, so it has none.
 */
final readonly class AccessLevel
{
    private function __construct(
        public bool $readOnly,
        public string $message,
    ) {}

    public static function full(): self
    {
        return new self(false, '');
    }

    public static function readOnly(string $message): self
    {
        return new self(true, $message);
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }
}
