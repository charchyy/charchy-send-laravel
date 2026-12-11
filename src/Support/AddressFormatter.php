<?php

namespace Charchy\Send\Laravel\Support;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Illuminate\Mail\Mailables\Address as MailableAddress;
use Symfony\Component\Mime\Address as SymfonyAddress;

/**
 * Addresses as the API reads them: `a@b.com` or `Name <a@b.com>`.
 *
 * A name is quoted when it has an RFC 5322 special (`"(),.:;<>@[\]`), so a
 * comma can never split it into two recipients. Kurdish and Arabic names are
 * sent as they are: the API encodes them (RFC 2047) when it sends. A line
 * break or control character anywhere is refused before anything is sent.
 */
final class AddressFormatter
{
    private const CONTROL = '/[\x00-\x1f\x7f]/';

    private const NEEDS_QUOTES = '/[",.:;()\[\]@\\\\]/';

    /**
     * One address, or a list of them, as a list of API address strings.
     *
     * Each address is a string (`a@b.com`, `Name <a@b.com>`), an array
     * (`['email' => …, 'name' => …]`, or `address` for `email`), a Symfony
     * `Address` or a Laravel `Mailables\Address`.
     *
     * @return list<string>
     *
     * @throws CharchySendException `validation_error`, nothing sent
     */
    public static function formatList(mixed $addresses, string $field): array
    {
        $isList = is_array($addresses) && array_is_list($addresses);
        $list = $isList ? $addresses : [$addresses];
        $formatted = [];
        foreach ($list as $index => $address) {
            $formatted[] = self::format($address, $isList ? "{$field}[{$index}]" : $field);
        }

        return $formatted;
    }

    /** @throws CharchySendException `validation_error`, nothing sent */
    public static function format(mixed $address, string $field): string
    {
        if (is_string($address)) {
            if (preg_match(self::CONTROL, $address) === 1) {
                throw CharchySendException::invalidInput($field, "{$field} contains a line break or control character.");
            }

            return trim($address);
        }

        [$email, $name] = match (true) {
            $address instanceof SymfonyAddress => [$address->getAddress(), $address->getName()],
            $address instanceof MailableAddress => [$address->address, $address->name],
            is_array($address) => [$address['email'] ?? $address['address'] ?? null, $address['name'] ?? null],
            default => [null, null],
        };
        if (! is_string($email)) {
            throw CharchySendException::invalidInput($field, "{$field} must be \"a@example.com\", \"Name <a@example.com>\" or ['email' => …, 'name' => …].");
        }

        return self::write($email, is_string($name) ? $name : null, $field);
    }

    /** `Name <email>`, the name quoted and escaped when it needs to be. */
    public static function write(string $email, ?string $name, string $field): string
    {
        // Control characters are checked BEFORE trimming: a trailing CR/LF is still an injection attempt.
        if (preg_match(self::CONTROL, $email) === 1) {
            throw CharchySendException::invalidInput("{$field}.email", "{$field}.email contains a line break or control character.");
        }
        $email = trim($email);
        if ($email === '' || preg_match('/[\s<>]/', $email) === 1 || ! str_contains($email, '@')) {
            throw CharchySendException::invalidInput("{$field}.email", "{$field}.email is not an email address.");
        }
        if (preg_match(self::CONTROL, (string) $name) === 1) {
            throw CharchySendException::invalidInput("{$field}.name", "{$field}.name contains a line break or control character.");
        }
        $name = trim((string) $name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/[<>]/', $name) === 1) {
            throw CharchySendException::invalidInput("{$field}.name", "{$field}.name can't contain < or >.");
        }
        if (preg_match(self::NEEDS_QUOTES, $name) === 1) {
            $name = '"'.addcslashes($name, '\\"').'"';
        }

        return "{$name} <{$email}>";
    }
}
