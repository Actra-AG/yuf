<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\core;

/**
 * Describes a request for the error log without secrets (control characters of values are escaped, so a value stays
 * on its line): the request line (without the query string), host, IP
 * address, user agent, referrer (without query string and fragment), a fixed list of server variables, the query
 * parameters with masked values, the names and value lengths (never the values: passwords, codes and personal data)
 * of the post parameters, the names of the uploaded files and the names (never the values) of the cookies.
 *
 * A value is masked (`***`) if the parameter name contains one of `SECRET_NAME_PARTS` (case-insensitive), at any
 * depth; an array under such a name is masked as a whole. The list masks some harmless names too (`shipping`
 * contains `pin`): a secret in the log is worse.
 *
 * @internal
 */
final readonly class RequestLogFormatter
{
    public const string MASK = '***';

    /** Parts of parameter names whose values are masked. */
    private const array SECRET_NAME_PARTS = [
        'passw',
        'pwd',
        'pass_',
        'token',
        'secret',
        'csrf',
        'key',
        'auth',
        'pin',
        'otp',
        'code',
        'iban',
        'card',
        'cvc',
        'cvv',
        'session',
        'sig',
        'ticket',
        'loginrequest',
    ];

    /**
     * The server variables that are logged. Everything else is left out: the environment of the server may contain
     * secrets, and `REQUEST_URI`, `QUERY_STRING` and `HTTP_REFERER` contain the query string, which is logged masked
     * with the query parameters.
     */
    private const array SERVER_VARIABLES = [
        'REQUEST_METHOD',
        'SERVER_PROTOCOL',
        'HTTPS',
        'HTTP_HOST',
        'SERVER_NAME',
        'SERVER_PORT',
        'REMOTE_ADDR',
        'HTTP_USER_AGENT',
        'HTTP_ACCEPT_LANGUAGE',
        'CONTENT_TYPE',
        'CONTENT_LENGTH',
        'SCRIPT_NAME',
    ];

    /**
     * The entry of a CLI script (`FileLogger` without request): its path, never its arguments (they may contain
     * secrets).
     */
    public function formatCli(string $scriptPath): string
    {
        return 'Request: CLI ' . $this->singleLine(text: $scriptPath);
    }

    public function format(HttpRequest $httpRequest): string
    {
        $lines = [
            'Request: ' . $this->singleLine(text: $httpRequest->getMethod()->value . ' ' . $httpRequest->getPath()),
            'Host: ' . $this->singleLine(text: $httpRequest->getHost()),
            'IP address: ' . $this->singleLine(text: $httpRequest->getRemoteAddress()),
            'User agent: ' . $this->singleLine(text: $httpRequest->getUserAgent()),
            'Referrer: ' . $this->singleLine(text: $this->withoutQueryAndFragment(url: $httpRequest->getReferrer())),
            '',
            'Server variables (allow-list):',
        ];
        $serverVariables = $httpRequest->getServerVariables();
        foreach (RequestLogFormatter::SERVER_VARIABLES as $name) {
            if (array_key_exists(key: $name, array: $serverVariables)) {
                $lines[] = $name . ' = ' . $this->singleLine(text: $serverVariables[$name]);
            }
        }
        $lines[] = '';
        $lines[] = 'Query parameters (secrets masked) = '
            . $this->printValues(values: $this->maskSecrets(values: $httpRequest->getQueryParameters()));
        $lines[] = '';
        $lines[] = 'Post parameters (names and lengths) = '
            . $this->printValues(values: $this->describeLengths(values: $httpRequest->getPostParameters()));
        $lines[] = '';
        $lines[] = 'Uploaded files = '
            . $this->printValues(values: $this->maskSecrets(values: $this->withoutTemporaryPaths(
                values: $httpRequest->getRawFiles(),
            )));
        $lines[] = '';
        $lines[] = 'Cookie names = ' . $this->singleLine(
            text: implode(separator: ', ', array: array_keys(array: $httpRequest->listCookies())),
        );

        return implode(separator: PHP_EOL, array: $lines);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    public function maskSecrets(array $values): array
    {
        $masked = [];
        foreach ($values as $name => $value) {
            if ($this->isSecretName(name: $name)) {
                $masked[$name] = RequestLogFormatter::MASK;
            } elseif (is_array(value: $value)) {
                $masked[$name] = $this->maskSecrets(values: $value);
            } else {
                $masked[$name] = $value;
            }
        }

        return $masked;
    }

    /**
     * The values replaced by their length, e.g. `(5 characters)`, arrays kept as structure.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function describeLengths(array $values): array
    {
        $described = [];
        foreach ($values as $name => $value) {
            $described[$name] = match (true) {
                is_array(value: $value) => $this->describeLengths(values: $value),
                is_string(value: $value) => '(' . mb_strlen(string: $value) . ' characters)',
                default => '(' . get_debug_type(value: $value) . ')',
            };
        }

        return $described;
    }

    private function isSecretName(int|string $name): bool
    {
        $lowerCaseName = strtolower(string: (string) $name);
        foreach (RequestLogFormatter::SECRET_NAME_PARTS as $secretNamePart) {
            if (str_contains(haystack: $lowerCaseName, needle: $secretNamePart)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function withoutTemporaryPaths(array $values): array
    {
        $result = [];
        foreach ($values as $name => $value) {
            if ($name === 'tmp_name') {
                continue;
            }
            $result[$name] = is_array(value: $value) ? $this->withoutTemporaryPaths(values: $value) : $value;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private function printValues(array $values): string
    {
        return print_r(value: $this->escapeValues(values: $values), return: true);
    }

    private function withoutQueryAndFragment(string $url): string
    {
        return substr(string: $url, offset: 0, length: strcspn(string: $url, characters: '?#'));
    }

    /**
     * A value from the request must not break the lines of the log (log forging).
     */
    private function singleLine(string $text): string
    {
        return RequestLogFormatter::escapeControlCharacters(text: $text);
    }

    /**
     * Writes line feed and carriage return as `\n` and `\r`, every other control character as `\x` and two hex digits
     * (`\x1f`), so a value cannot break or forge the lines of the log.
     */
    public static function escapeControlCharacters(string $text): string
    {
        return preg_replace_callback(
            pattern: '/[\x00-\x1F\x7F]/',
            callback: static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                default => '\x' . bin2hex(string: $match[0]),
            },
            subject: $text,
        ) ?? '';
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function escapeValues(array $values): array
    {
        $escaped = [];
        foreach ($values as $name => $value) {
            $escapedName = is_string(value: $name) ? RequestLogFormatter::escapeControlCharacters(text: $name) : $name;
            $escaped[$escapedName] = match (true) {
                is_array(value: $value) => $this->escapeValues(values: $value),
                is_string(value: $value) => RequestLogFormatter::escapeControlCharacters(text: $value),
                default => $value,
            };
        }

        return $escaped;
    }
}
