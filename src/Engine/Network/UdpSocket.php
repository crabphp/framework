<?php

declare(strict_types=1);

namespace Crab\Engine\Network;

use Closure;
use Crab\Engine\EventLoop;
use Crab\Engine\FailureReporter;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * A nonblocking UDP socket: bound, it exchanges datagrams with anyone;
 * connected, with one peer. Callbacks must not suspend.
 *
 * Addresses are numeric, '192.0.2.1:53' or '[2001:db8::1]:53', since looking
 * up a name would hold the worker; DnsResolver finds a name's addresses.
 */
final class UdpSocket
{
    /**
     * More than the largest datagram, so that none is cut short.
     */
    private const READ_SIZE = 65_536;
    private const MAX_READS = 64;
    private const READ_BUDGET = 262_144;

    /**
     * The address this socket has, kept after it closes.
     */
    public readonly string $localAddress;

    private ?string $watcher = null;
    private ?Closure $messageHandler = null;
    /**
     * @var list<Closure>
     */
    private array $closeHandlers = [];
    private bool $closed = false;

    /**
     * @param resource $stream
     * @param string|null $remoteAddress The one peer of a connected socket; null on a bound one.
     */
    private function __construct(
        private readonly EventLoop $loop,
        private mixed $stream,
        public readonly ?string $remoteAddress,
    ) {
        stream_set_blocking($stream, false);
        $this->localAddress = (string) stream_socket_get_name($stream, false);
    }

    /**
     * Receives from anyone on an address of this machine; port 0 takes a free
     * one. Needs PHP's sockets extension: a UDP socket opened by PHP's streams
     * always has SO_REUSEADDR, with which two of them silently share a port.
     *
     * @param string $host An IP address. '::' also receives IPv4 where the system allows it, from peers written '[::ffff:192.0.2.1]:53'.
     * @throws RuntimeException When it cannot bind, with the system's error number as its code.
     */
    public static function bind(EventLoop $loop, string $host = '0.0.0.0', int $port = 0): self
    {
        self::assertAddress($host, $port, 0);
        if (!extension_loaded('sockets')) {
            throw new RuntimeException('Binding a UDP socket needs the sockets PHP extension; enable ext-sockets.');
        }
        $address = self::format($host, $port);
        $socket = @socket_create(str_contains($host, ':') ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            $code = socket_last_error();
            throw new RuntimeException("Could not open a UDP socket for {$address}: " . socket_strerror($code), $code);
        }
        if (!@socket_bind($socket, $host, $port)) {
            $code = socket_last_error($socket);
            throw new RuntimeException("Could not bind udp://{$address}: " . socket_strerror($code), $code);
        }
        $stream = @socket_export_stream($socket);
        if ($stream === false) {
            throw new RuntimeException("Could not watch the UDP socket bound to {$address}.");
        }
        return new self($loop, $stream, null);
    }

    /**
     * Exchanges datagrams with one peer only; the system drops what others
     * send. Nothing is sent yet, so a peer that is not there is not noticed.
     *
     * @param string $host An IP address.
     * @throws RuntimeException When the system has no way to the address, with its error number as the code.
     */
    public static function connect(EventLoop $loop, string $host, int $port): self
    {
        self::assertAddress($host, $port, 1);
        $address = self::format($host, $port);
        $stream = @stream_socket_client("udp://{$address}", $code, $reason);
        if ($stream === false) {
            throw new RuntimeException("Could not connect udp://{$address}: {$reason}", $code);
        }
        return new self($loop, $stream, (string) stream_socket_get_name($stream, true));
    }

    /**
     * Until a handler is set, datagrams wait in the system's buffer. A
     * handler that throws is reported, and the socket goes on.
     *
     * @param callable(self, string, string): void $handler Given the bytes and the sender's address. Replaces the current one.
     */
    public function onMessage(callable $handler): self
    {
        if ($this->closed) {
            return $this;
        }
        $this->messageHandler = Closure::fromCallable($handler);
        $this->watcher ??= $this->loop->onReadable($this->stream, $this->receive(...));
        return $this;
    }

    /**
     * @param callable(self): void $handler Runs after the socket is closed, or at once when it already is.
     */
    public function onClose(callable $handler): self
    {
        $handler = Closure::fromCallable($handler);
        if ($this->closed) {
            $this->notifyClosed($handler);
        } else {
            $this->closeHandlers[] = $handler;
        }
        return $this;
    }

    /**
     * Sends one datagram, or none of it: nothing is queued and it never
     * waits. False when the socket is closed or the system refused the
     * datagram, as when its buffer is full or the datagram is too large. On a
     * connected socket it can also be the peer's refusal of an earlier one.
     *
     * @param string|null $address Whom to send to; a connected socket needs none and takes only its peer's.
     */
    public function send(string $bytes, ?string $address = null): bool
    {
        if ($this->closed) {
            return false;
        }
        if ($this->remoteAddress !== null) {
            if ($address !== null && $address !== $this->remoteAddress) {
                throw new LogicException(
                    "This UDP socket is connected to {$this->remoteAddress}; send to {$address} from a bound one.",
                );
            }
            return @stream_socket_sendto($this->stream, $bytes) === strlen($bytes);
        }
        if ($address === null) {
            throw new LogicException('A bound UDP socket has no peer; give send() the address to send to.');
        }
        // PHP would look a name up here, holding the worker.
        if (!self::isAddress($address)) {
            throw new InvalidArgumentException(
                "Send a datagram to an IP address and port, as 192.0.2.1:53 or [2001:db8::1]:53, not {$address}.",
            );
        }
        return @stream_socket_sendto($this->stream, $bytes, 0, $address) === strlen($bytes);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->watcher !== null) {
            $this->loop->cancel($this->watcher);
            $this->watcher = null;
        }
        fclose($this->stream);
        $this->stream = null;
        $this->messageHandler = null;
        $handlers = $this->closeHandlers;
        $this->closeHandlers = [];
        foreach ($handlers as $handler) {
            $this->notifyClosed($handler);
        }
    }

    private function receive(): void
    {
        $bytes = 0;
        for ($reads = 0; $reads < self::MAX_READS && $bytes < self::READ_BUDGET && !$this->closed; ++$reads) {
            $peer = null;
            $message = @stream_socket_recvfrom($this->stream, self::READ_SIZE, 0, $peer);
            if ($message === false) {
                // Nothing left, or a connected peer's port was unreachable, which
                // reading has cleared: datagrams behind it wake the loop again.
                return;
            }
            $bytes += strlen($message);
            try {
                ($this->messageHandler)($this, $message, $this->remoteAddress ?? (string) $peer);
            } catch (Throwable $error) {
                FailureReporter::report('UDP message handler failed', $error);
            }
        }
    }

    private function notifyClosed(Closure $handler): void
    {
        try {
            $handler($this);
        } catch (Throwable $error) {
            FailureReporter::report('UDP close handler failed', $error);
        }
    }

    private static function assertAddress(string $host, int $port, int $lowestPort): void
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(
                "A UDP socket takes an IP address, not {$host}; look a name up with DnsResolver.",
            );
        }
        if ($port < $lowestPort || $port > 65_535) {
            throw new InvalidArgumentException("A UDP port is between {$lowestPort} and 65535, not {$port}.");
        }
    }

    private static function format(string $host, int $port): string
    {
        return str_contains($host, ':') ? "[{$host}]:{$port}" : "{$host}:{$port}";
    }

    /**
     * Port 0 passes, for the system to refuse: a datagram can claim to come
     * from it, and answering its sender must not throw.
     */
    private static function isAddress(string $address): bool
    {
        if (preg_match('/^(?:\[([^\]]+)\]|([^:]+)):(\d{1,5})$/D', $address, $parts) !== 1 || (int) $parts[3] > 65_535) {
            return false;
        }
        return $parts[1] !== ''
            ? filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            : filter_var($parts[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }
}
