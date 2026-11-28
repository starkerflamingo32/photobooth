<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Web;

use Photobooth\Booth\Print\Service\StateStore;

/**
 * Web side of the socket to booth-printd: one JSON request, one JSON answer
 * (Method → Source layout).
 */
final class ServiceClient
{
    public function __construct(
        private readonly StateStore $store = new StateStore(''),
    ) {
    }

    public static function create(): self
    {
        return new self(new StateStore(StateStore::defaultDir()));
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function call(array $request, float $timeout = 5.0): array
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client('unix://' . $this->store->socketPath(), $errno, $errstr, $timeout);
        if ($sock === false) {
            throw new ServiceUnavailable('booth-printd not reachable: ' . $errstr);
        }
        stream_set_timeout($sock, (int) ceil($timeout));
        fwrite($sock, json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $line = fgets($sock);
        fclose($sock);
        $resp = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($resp)) {
            throw new ServiceUnavailable('booth-printd gave no answer');
        }
        return $resp;
    }

    /** @return array<string, mixed>|null the last state the service wrote */
    public function readState(): ?array
    {
        return $this->store->readState();
    }
}
