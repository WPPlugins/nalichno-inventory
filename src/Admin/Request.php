<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Admin;

final class Request
{
    public static function isPost(): bool
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact comparison with the server-provided HTTP method.
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    }

    /** Call after the handler's permission and nonce checks, except when choosing the nonce action. */
    public static function post(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies the action nonce before processing these values.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }

    /** Call after the handler's permission and nonce checks. */
    public static function textarea(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The handler verifies the action nonce before reading the textarea.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : '';
    }
}
