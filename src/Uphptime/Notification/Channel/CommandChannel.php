<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Lachlan de Waard <lachlan.00@gmail.com>, 2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Uphptime\Notification\Channel;

use Uphptime\Notification\ChannelInterface;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Secret\SecretStore;

/**
 * Runs a fixed executable with the event as JSON on stdin and as UPHPTIME_* environment variables. There is no shell
 * and no event data in the arguments. The process gets a clean environment (not the node's own, which may hold
 * secrets), is killed when the timeout passes, and counts as delivered only when it exits 0.
 */
final class CommandChannel implements ChannelInterface
{
    private const MAX_STDERR_BYTES = 4096;

    private const MAX_STDERR_IN_MESSAGE = 200;

    /**
     * @param list<string> $command the executable (an absolute path) followed by its fixed arguments
     * @param array<string, string> $secretEnvironment environment variable name => secret name, read when the command runs
     * @param array<string, string> $baseEnvironment variables passed through from the node, such as PATH
     */
    public function __construct(
        private readonly string $channelName,
        private readonly array $command,
        private readonly array $secretEnvironment,
        private readonly ?int $timeoutCapSeconds,
        private readonly SecretStore $secrets,
        private readonly array $baseEnvironment,
    ) {}

    public function send(NotificationEvent $event, int $timeoutSeconds): void
    {
        $timeout     = max(1, $this->timeoutCapSeconds === null ? $timeoutSeconds : min($timeoutSeconds, $this->timeoutCapSeconds));
        $environment = $this->environment($event);
        $payload     = json_encode($event->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        $process = @proc_open(
            $this->command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname($this->command[0]),
            $environment,
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            throw new DeliveryFailedException('The command could not be started (check that it exists and is executable).');
        }

        // The payload is small, so this returns at once even if the command never reads it; a command that exits early only breaks the pipe.
        @fwrite($pipes[0], $payload);
        fclose($pipes[0]);

        $this->waitFor($process, [$pipes[1], $pipes[2]], $pipes[2], $timeout);
    }

    // Reads whatever is waiting on stdout (thrown away) and stderr (its tail kept); while the process runs it waits up to 100 ms for output.
    /**
     * @param resource[] $outputs
     * @param resource $stderr
     */
    private function drain(array $outputs, $stderr, string &$errorTail, ?float $deadline): void
    {
        $read      = $outputs;
        $write     = null;
        $except    = null;
        $remaining = $deadline === null ? 0.0 : max(0.0, $deadline - microtime(true));

        if (@stream_select($read, $write, $except, 0, (int) (min(0.1, $remaining) * 1_000_000)) === false) {
            return;
        }

        foreach ($read as $stream) {
            $chunk = fread($stream, 8192);
            if ($chunk !== false && $chunk !== '' && $stream === $stderr) {
                $errorTail = substr($errorTail . $chunk, -self::MAX_STDERR_BYTES);
            }
        }
    }

    /** @return array<string, string> */
    private function environment(NotificationEvent $event): array
    {
        $environment = $this->baseEnvironment + [
            'UPHPTIME_CHANNEL' => $this->channelName,
            'UPHPTIME_EVENT_ID' => (string) $event->id,
            'UPHPTIME_KIND' => $event->kind->value,
            'UPHPTIME_SITE_ID' => $event->siteId,
            'UPHPTIME_SITE_NAME' => $event->siteName,
            'UPHPTIME_GROUPS' => implode(',', $event->groups),
            'UPHPTIME_OCCURRED_AT' => $event->occurredAt->format(DATE_ATOM),
            'UPHPTIME_DOWN_SINCE' => $event->downSince?->format(DATE_ATOM) ?? '',
            'UPHPTIME_DURATION_SECONDS' => $event->durationSeconds === null ? '' : (string) $event->durationSeconds,
            'UPHPTIME_ERROR' => $event->error ?? '',
            'UPHPTIME_SOURCE' => $event->source,
        ];

        foreach ($this->secretEnvironment as $variable => $secretName) {
            $value = $this->secrets->get($secretName);
            if ($value === null) {
                throw new DeliveryFailedException(sprintf('Secret "%s" is not set.', $secretName));
            }

            $environment[$variable] = $value;
        }

        // A NUL byte cannot be in an environment value, and site names and errors are data from outside. A variable with nothing to say is left unset (an empty one would be dropped anyway).
        $cleaned = array_map(static fn(string $value): string => str_replace("\0", '', $value), $environment);

        return array_filter($cleaned, static fn(string $value): bool => $value !== '');
    }

    private function failureMessage(?int $exitCode, string $errorTail): string
    {
        $message  = sprintf('The command exited with code %d', $exitCode ?? -1);
        $lastLine = trim($errorTail);
        if ($lastLine === '') {
            return $message . '.';
        }

        return $message . ': ' . substr(preg_replace('/\s+/', ' ', $lastLine) ?? '', -self::MAX_STDERR_IN_MESSAGE);
    }

    /**
     * @param resource $process
     * @param resource[] $outputs stdout then stderr, both read without blocking and then closed
     * @param resource $stderr
     */
    private function waitFor($process, array $outputs, $stderr, int $timeoutSeconds): void
    {
        foreach ($outputs as $output) {
            stream_set_blocking($output, false);
        }

        $deadline  = microtime(true) + $timeoutSeconds;
        $errorTail = '';
        $exitCode  = null;
        $signal    = null;

        while (true) {
            $status = proc_get_status($process);

            $this->drain($outputs, $stderr, $errorTail, $status['running'] ? $deadline : null);

            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                $signal   = $status['signaled'] ? $status['termsig'] : null;

                break;
            }

            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);

                foreach ($outputs as $output) {
                    fclose($output);
                }

                proc_close($process);

                throw new DeliveryFailedException(sprintf('The command did not finish within %d seconds and was killed.', $timeoutSeconds));
            }
        }

        foreach ($outputs as $output) {
            fclose($output);
        }

        proc_close($process);

        if ($signal !== null) {
            throw new DeliveryFailedException(sprintf('The command was stopped by signal %d.', $signal));
        }

        if ($exitCode !== 0) {
            throw new DeliveryFailedException($this->failureMessage($exitCode, $errorTail));
        }
    }
}
