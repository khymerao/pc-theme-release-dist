<?php

declare(strict_types=1);

namespace ProCoders\ThemeRelease\Modules\Admin;

/**
 * The submitted form, unslashed. Values are read as strings; callers validate them.
 */
final readonly class Input
{
    /** @param array<string, mixed> $post */
    public function __construct(public string $method, private array $post)
    {
    }

    public static function fromGlobals(): self
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        // Nonce and capability are verified by Module::guard() before any value is used.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $post = 'POST' === $method ? wp_unslash($_POST) : [];

        return new self($method, $post);
    }

    /**
     * The display-only item args of the URL (a rollback or switch link), read like Screen::query(), so item() is the one
     * reader of "item, else theme" for links and forms alike (review 2, C4).
     */
    public static function fromQuery(): self
    {
        return new self('GET', ['item' => Screen::query('item'), 'theme' => Screen::query('theme')]);
    }

    public function text(string $key): string
    {
        $value = $this->post[$key] ?? '';

        return is_string($value) ? sanitize_text_field($value) : '';
    }

    /**
     * The item (theme stylesheet or plugin basename) a row action is about: the `item` field, or the `theme` field the
     * forms used before (M2: accepted for one release). One reader, so the capability guard and the action always act on
     * the same key.
     */
    public function item(): string
    {
        $item = $this->text('item');

        return '' !== $item ? $item : $this->text('theme');
    }

    /** Raw secret input: not passed through sanitize_text_field (it would alter characters); validated by Secrets. */
    public function secret(string $key): string
    {
        $value = $this->post[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    public function nonce(): string
    {
        return $this->text('_wpnonce');
    }
}
