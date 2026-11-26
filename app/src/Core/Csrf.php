<?php

declare(strict_types=1);

namespace Rapord\Core;

final class Csrf
{
    public function __construct(private readonly Session $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get('_csrf');
        if (!is_string($token) || strlen($token) < 32) {
            $token = Support::randomToken(32);
            $this->session->put('_csrf', $token);
        }

        return $token;
    }

    public function isValid(?string $token): bool
    {
        $expected = $this->session->get('_csrf');

        return is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * The chat page is opened through a public link and browsers cache it, so a visitor
     * may hold an older copy of the page without the admin session cookie. The chat
     * widget therefore signs its calls with the link token itself: nobody can submit
     * from a third-party page without knowing that secret.
     */
    public static function matchesLink(string $chatToken, ?string $value): bool
    {
        return is_string($value) && $value !== '' && hash_equals($chatToken, $value);
    }
}
