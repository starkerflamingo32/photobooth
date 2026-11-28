<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Cups;

/**
 * Minimal IPP/1.1 (RFC 8010) encoder and decoder for the few read operations
 * the CUPS status interface needs, plus HTTP transport to cupsd over TCP or
 * its local socket. No CUPS client library or ipptool needed.
 */
final class Ipp
{
    public const GET_JOB_ATTRIBUTES = 0x0009;
    public const GET_JOBS = 0x000A;
    public const GET_PRINTER_ATTRIBUTES = 0x000B;

    public const TAG_OPERATION = 0x01;
    public const TAG_JOB = 0x02;
    public const TAG_END = 0x03;
    public const TAG_PRINTER = 0x04;

    public const V_INTEGER = 0x21;
    public const V_BOOLEAN = 0x22;
    public const V_ENUM = 0x23;
    public const V_TEXT = 0x41;
    public const V_NAME = 0x42;
    public const V_KEYWORD = 0x44;
    public const V_URI = 0x45;
    public const V_CHARSET = 0x47;
    public const V_LANGUAGE = 0x48;

    private static int $requestId = 1;

    /**
     * @param list<array{0: int, 1: string, 2: list<int|string|bool>}> $attributes operation attributes after charset / language
     */
    public static function encodeRequest(int $operation, array $attributes, ?int $requestId = null): string
    {
        $out = pack('CCnN', 2, 0, $operation, $requestId ?? self::$requestId++);
        $out .= chr(self::TAG_OPERATION);
        $all = array_merge([
            [self::V_CHARSET, 'attributes-charset', ['utf-8']],
            [self::V_LANGUAGE, 'attributes-natural-language', ['en']],
        ], $attributes);
        foreach ($all as [$tag, $name, $values]) {
            foreach (array_values($values) as $i => $value) {
                $out .= chr($tag) . self::str($i === 0 ? $name : '') . self::str(self::encodeValue($tag, $value));
            }
        }
        return $out . chr(self::TAG_END);
    }

    private static function encodeValue(int $tag, int|string|bool $value): string
    {
        return match ($tag) {
            self::V_INTEGER, self::V_ENUM => pack('N', (int) $value & 0xFFFFFFFF),
            self::V_BOOLEAN => chr($value ? 1 : 0),
            default => (string) $value,
        };
    }

    private static function str(string $s): string
    {
        return pack('n', strlen($s)) . $s;
    }

    /**
     * Decode a response into its status code and attribute groups. Each group
     * is ['tag' => group tag, 'attrs' => [name => list<value>]]. Collections
     * are skipped (none of the requested attributes is one).
     *
     * @return array{status: int, groups: list<array{tag: int, attrs: array<string, list<mixed>>}>}
     */
    public static function decodeResponse(string $data): array
    {
        if (strlen($data) < 8) {
            throw new \RuntimeException('IPP response too short');
        }
        $status = (ord($data[2]) << 8) | ord($data[3]);
        $pos = 8;
        $len = strlen($data);
        $groups = [];
        $group = null;
        $last = null;
        $skipDepth = 0;
        while ($pos < $len) {
            $tag = ord($data[$pos++]);
            if ($tag === self::TAG_END) {
                break;
            }
            if ($tag < 0x10) {
                if ($group !== null) {
                    $groups[] = $group;
                }
                $group = ['tag' => $tag, 'attrs' => []];
                $last = null;
                continue;
            }
            $nameLen = self::u16($data, $pos);
            $name = substr($data, $pos + 2, $nameLen);
            $pos += 2 + $nameLen;
            $valueLen = self::u16($data, $pos);
            $raw = substr($data, $pos + 2, $valueLen);
            $pos += 2 + $valueLen;
            if ($tag === 0x34) {
                $skipDepth++;
                continue;
            }
            if ($tag === 0x37) {
                $skipDepth = max(0, $skipDepth - 1);
                continue;
            }
            if ($skipDepth > 0 || $group === null) {
                continue;
            }
            if ($nameLen > 0) {
                $last = $name;
                $group['attrs'][$last] = [];
            }
            if ($last !== null) {
                $group['attrs'][$last][] = self::decodeValue($tag, $raw);
            }
        }
        if ($group !== null) {
            $groups[] = $group;
        }
        return ['status' => $status, 'groups' => $groups];
    }

    private static function u16(string $data, int $pos): int
    {
        if ($pos + 2 > strlen($data)) {
            throw new \RuntimeException('IPP response truncated');
        }
        return (ord($data[$pos]) << 8) | ord($data[$pos + 1]);
    }

    private static function decodeValue(int $tag, string $raw): mixed
    {
        switch ($tag) {
            case self::V_INTEGER:
            case self::V_ENUM:
                $b = str_pad($raw, 4, "\0", STR_PAD_LEFT);
                $v = (ord($b[0]) << 24) | (ord($b[1]) << 16) | (ord($b[2]) << 8) | ord($b[3]);
                return $v >= 0x80000000 ? $v - 0x100000000 : $v;
            case self::V_BOOLEAN:
                return $raw !== '' && ord($raw[0]) !== 0;
            case 0x35:
            case 0x36:
                // textWithLanguage / nameWithLanguage
                $langLen = self::u16($raw, 0);
                $textLen = self::u16($raw, 2 + $langLen);
                return substr($raw, 4 + $langLen, $textLen);
        }
        if ($tag >= 0x10 && $tag <= 0x1F) {
            return null;
        }
        return $raw;
    }

    /**
     * POST an IPP request to cupsd and return the raw IPP response body.
     *
     * @param string $server "host[:port]" or a socket path starting with "/"
     */
    public static function post(string $server, string $path, string $body, float $timeout = 5.0): string
    {
        if (str_starts_with($server, '/')) {
            $address = 'unix://' . $server;
            $host = 'localhost';
        } else {
            $hostPort = str_contains($server, ':') ? $server : $server . ':631';
            $address = 'tcp://' . $hostPort;
            $host = $hostPort;
        }
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($address, $errno, $errstr, $timeout);
        if ($sock === false) {
            throw new \RuntimeException('CUPS not reachable at ' . $server . ': ' . $errstr);
        }
        stream_set_timeout($sock, (int) ceil($timeout));
        $request = 'POST ' . $path . " HTTP/1.1\r\nHost: " . $host . "\r\nContent-Type: application/ipp\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
        fwrite($sock, $request);
        $response = stream_get_contents($sock);
        $meta = stream_get_meta_data($sock);
        fclose($sock);
        if ($response === false || $meta['timed_out']) {
            throw new \RuntimeException('CUPS did not answer in time');
        }
        return self::httpBody($response);
    }

    public static function httpBody(string $response): string
    {
        $split = strpos($response, "\r\n\r\n");
        if ($split === false) {
            throw new \RuntimeException('malformed HTTP response from CUPS');
        }
        $head = substr($response, 0, $split);
        $body = substr($response, $split + 4);
        if (!preg_match('#^HTTP/1\.[01] 200#', $head)) {
            throw new \RuntimeException('CUPS HTTP error: ' . strtok($head, "\r\n"));
        }
        if (preg_match('/^Transfer-Encoding:\s*chunked/mi', $head)) {
            $decoded = '';
            $pos = 0;
            while (($eol = strpos($body, "\r\n", $pos)) !== false) {
                $size = hexdec(trim(substr($body, $pos, $eol - $pos)));
                if ($size === 0) {
                    break;
                }
                $decoded .= substr($body, $eol + 2, (int) $size);
                $pos = $eol + 2 + (int) $size + 2;
            }
            return $decoded;
        }
        return $body;
    }
}
