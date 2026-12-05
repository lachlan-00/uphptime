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

namespace Uphptime\Tests\Notification\Channel;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Uphptime\Notification\Channel\CommandChannel;
use Uphptime\Notification\Channel\CommandChannelFactory;
use Uphptime\Notification\ChannelRegistry;
use Uphptime\Notification\DeliveryFailedException;
use Uphptime\Notification\DeliveryStatus;
use Uphptime\Notification\EventKind;
use Uphptime\Notification\NotificationDispatcher;
use Uphptime\Notification\NotificationEvent;
use Uphptime\Secret\SecretStore;
use Uphptime\Support\AtomicWriter;
use Uphptime\Tests\Storage\InMemoryDeliveryRepository;
use Uphptime\Tests\Storage\InMemoryEventRepository;
use Uphptime\Tests\Support\FakeClock;

// These run real child processes (PHP itself, so no shell is involved).
final class CommandChannelTest extends TestCase
{
    private string $directory;

    public function testACommandStoppedBySignalFails(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('Needs the posix extension.');
        }

        $this->expectException(DeliveryFailedException::class);
        $this->expectExceptionMessage('stopped by signal 9');

        $this->channel($this->script('signal'))->send($this->down(), 10);
    }

    public function testACommandThatCannotBeStartedFails(): void
    {
        $channel = new CommandChannel('hook', ['/nonexistent/uphptime/binary'], [], null, $this->secrets(), ['PATH' => (string) getenv('PATH')]);

        $this->expectException(DeliveryFailedException::class);

        $channel->send($this->down(), 10);
    }

    public function testACommandThatIgnoresStdinAndExitsAtOnceStillSucceeds(): void
    {
        $this->channel($this->script('quiet'))->send($this->down(), 10);

        $this->addToAssertionCount(1);
    }

    public function testACommandThatRunsTooLongIsKilledAtTheTimeout(): void
    {
        $started = microtime(true);

        try {
            $this->channel($this->script('sleep'))->send($this->down(), 1);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('The command did not finish within 1 seconds and was killed.', $deliveryFailedException->getMessage());
        }

        self::assertLessThan(5.0, microtime(true) - $started);
        $this->assertProcessGone((int) file_get_contents($this->directory . '/pid'));
    }

    public function testADispatcherDeliversThroughARealCommandAndRecordsIt(): void
    {
        $events     = new InMemoryEventRepository();
        $deliveries = new InMemoryDeliveryRepository();
        $registry   = new ChannelRegistry(['oncall' => ['type' => 'command', 'command' => [PHP_BINARY, $this->script('record'), $this->directory . '/out.json']]], [new CommandChannelFactory($this->secrets())]);
        $dispatcher = new NotificationDispatcher($events, $deliveries, $registry, new FakeClock());

        $dispatcher->run(30);
        $stored  = $events->append($this->down());
        $summary = $dispatcher->run(30);

        self::assertSame(1, $summary->sent);
        self::assertSame(DeliveryStatus::Sent, $deliveries->find($stored->id, 'oncall')?->status);
        self::assertSame('oncall', $this->recorded()['env']['UPHPTIME_CHANNEL']);
    }

    public function testAMissingSecretFailsWithoutRunningTheCommand(): void
    {
        try {
            $this->channel($this->script('record'), [], ['ALERT_TOKEN' => 'alert_token'])->send($this->down(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('Secret "alert_token" is not set.', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }

        self::assertFileDoesNotExist($this->directory . '/out.json');
    }

    public function testANonZeroExitFailsAndKeepsTheTailOfStderr(): void
    {
        try {
            $this->channel($this->script('fail'))->send($this->down(), 10);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertSame('The command exited with code 3: boom: bad token', $deliveryFailedException->getMessage());
            self::assertTrue($deliveryFailedException->retryable);
        }
    }

    public function testANulByteInEventDataIsDroppedFromTheEnvironment(): void
    {
        $event = new NotificationEvent(1, EventKind::Down, 'site-a', "a\0b", [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, null, 'self');

        $this->channel($this->script('record'))->send($event, 10);

        self::assertSame('ab', $this->recorded()['env']['UPHPTIME_SITE_NAME']);
    }

    public function testARecoveryCarriesItsDurationAndDownSince(): void
    {
        $event = new NotificationEvent(43, EventKind::Recovered, 'site-a', 'Shop', [], new DateTimeImmutable('2026-01-01T00:10:00+00:00'), new DateTimeImmutable('2026-01-01T00:00:00+00:00'), 600, null, 'self');

        $this->channel($this->script('record'))->send($event, 10);

        $env = $this->recorded()['env'];
        self::assertSame('recovered', $env['UPHPTIME_KIND']);
        self::assertSame('600', $env['UPHPTIME_DURATION_SECONDS']);
        self::assertSame('2026-01-01T00:00:00+00:00', $env['UPHPTIME_DOWN_SINCE']);
        self::assertArrayNotHasKey('UPHPTIME_ERROR', $env);
        self::assertArrayNotHasKey('UPHPTIME_GROUPS', $env);
    }

    public function testCommandOutputIsReadWithoutHangingOrKeepingItAll(): void
    {
        $this->channel($this->script('flood'))->send($this->down(), 20);

        try {
            $this->channel($this->script('flood'), ['fail'])->send($this->down(), 20);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertLessThanOrEqual(260, strlen($deliveryFailedException->getMessage()));
            self::assertStringStartsWith('The command exited with code 4: ', $deliveryFailedException->getMessage());
        }
    }

    public function testFixedArgumentsArePassedAndNothingFromTheEventReachesTheCommandLine(): void
    {
        $event = new NotificationEvent(1, EventKind::Down, 'site-a', '$(touch PWNED); `touch PWNED2` "quoted" \'single\' | cat', [], new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, '; touch PWNED3', 'self');

        $this->channel($this->script('record'), ['fixed-argument'])->send($event, 10);

        $seen = $this->recorded();
        self::assertSame([$this->script('record'), $this->directory . '/out.json', 'fixed-argument'], $seen['argv']);
        self::assertSame($event->siteName, $seen['env']['UPHPTIME_SITE_NAME']);
        self::assertSame('; touch PWNED3', $seen['env']['UPHPTIME_ERROR']);
        self::assertSame($event->siteName, json_decode($seen['stdin'], true)['site_name']);
        self::assertSame([], glob($this->directory . '/PWNED*') ?: []);
        self::assertFileDoesNotExist(getcwd() . '/PWNED');
    }

    public function testPassesTheEventAsJsonOnStdinAndAsEnvironmentVariables(): void
    {
        $this->channel($this->script('record'))->send($this->down(['prod', 'web']), 10);

        $seen = $this->recorded();
        $json = json_decode($seen['stdin'], true);
        self::assertSame(42, $json['id']);
        self::assertSame('down', $json['kind']);
        self::assertSame('http_503', $json['error']);
        self::assertSame(['prod', 'web'], $json['groups']);
        self::assertSame('hook', $seen['env']['UPHPTIME_CHANNEL']);
        self::assertSame('42', $seen['env']['UPHPTIME_EVENT_ID']);
        self::assertSame('down', $seen['env']['UPHPTIME_KIND']);
        self::assertSame('site-a', $seen['env']['UPHPTIME_SITE_ID']);
        self::assertSame('Shop', $seen['env']['UPHPTIME_SITE_NAME']);
        self::assertSame('prod,web', $seen['env']['UPHPTIME_GROUPS']);
        self::assertSame('2026-01-01T00:00:00+00:00', $seen['env']['UPHPTIME_OCCURRED_AT']);
        self::assertArrayNotHasKey('UPHPTIME_DOWN_SINCE', $seen['env'], 'a variable with nothing to say is left unset');
        self::assertArrayNotHasKey('UPHPTIME_DURATION_SECONDS', $seen['env']);
        self::assertSame('http_503', $seen['env']['UPHPTIME_ERROR']);
        self::assertSame('self', $seen['env']['UPHPTIME_SOURCE']);
    }

    public function testRunsInTheDirectoryOfTheExecutable(): void
    {
        $this->channel($this->script('record'))->send($this->down(), 10);

        self::assertSame(realpath(dirname(PHP_BINARY)), realpath($this->recorded()['cwd']));
    }

    public function testSecretsComeFromTheSecretStoreIntoNamedVariables(): void
    {
        $this->writeSecrets(['alert_token' => 'tok-123']);

        $this->channel($this->script('record'), [], ['ALERT_TOKEN' => 'alert_token'])->send($this->down(), 10);

        self::assertSame('tok-123', $this->recorded()['env']['ALERT_TOKEN']);
    }

    public function testTheChannelsOwnTimeoutCanOnlyShortenTheOneItIsGiven(): void
    {
        $started = microtime(true);

        try {
            $this->channel($this->script('sleep'), [], [], 1)->send($this->down(), 30);
            self::fail('Expected the delivery to fail.');
        } catch (DeliveryFailedException $deliveryFailedException) {
            self::assertStringContainsString('within 1 seconds', $deliveryFailedException->getMessage());
        }

        self::assertLessThan(6.0, microtime(true) - $started);
    }

    public function testTheCommandGetsACleanEnvironmentNotTheNodesOwn(): void
    {
        putenv('UPHPTIME_SECRET_LEAK=do-not-pass-on');
        putenv('SOME_NODE_VARIABLE=nor-this');

        try {
            $this->channel($this->script('record'))->send($this->down(), 10);
        } finally {
            putenv('UPHPTIME_SECRET_LEAK');
            putenv('SOME_NODE_VARIABLE');
        }

        $env = $this->recorded()['env'];
        self::assertArrayNotHasKey('UPHPTIME_SECRET_LEAK', $env);
        self::assertArrayNotHasKey('SOME_NODE_VARIABLE', $env);
        self::assertArrayHasKey('PATH', $env);
    }

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('These tests run POSIX child processes.');
        }

        $this->directory = sys_get_temp_dir() . '/uphptime-command-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        foreach (glob($this->directory . '/.*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        rmdir($this->directory);
    }

    private function assertProcessGone(int $pid): void
    {
        self::assertGreaterThan(0, $pid);

        for ($attempt = 0; $attempt < 20 && file_exists('/proc/' . $pid); $attempt++) {
            usleep(100_000);
        }

        self::assertFileDoesNotExist('/proc/' . $pid, 'the timed out command must not be left running');
    }

    /**
     * @param string[] $arguments
     * @param array<string, string> $secretEnvironment
     */
    private function channel(string $script, array $arguments = [], array $secretEnvironment = [], ?int $timeoutCap = null): CommandChannel
    {
        $command = [PHP_BINARY, $script, $this->directory . '/out.json', ...$arguments];

        return new CommandChannel('hook', $command, $secretEnvironment, $timeoutCap, $this->secrets(), ['PATH' => (string) getenv('PATH')]);
    }

    /** @param string[] $groups */
    private function down(array $groups = []): NotificationEvent
    {
        return new NotificationEvent(42, EventKind::Down, 'site-a', 'Shop', $groups, new DateTimeImmutable('2026-01-01T00:00:00+00:00'), null, null, 'http_503', 'self');
    }

    /** @return array{stdin: string, env: array<string, string>, argv: string[], cwd: string} */
    private function recorded(): array
    {
        $decoded = json_decode((string) file_get_contents($this->directory . '/out.json'), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function script(string $name): string
    {
        $path = $this->directory . '/' . $name . '.php';

        if (!is_file($path)) {
            file_put_contents($path, $this->scriptSource($name));
        }

        return $path;
    }

    private function scriptSource(string $name): string
    {
        return match ($name) {
            'record' => '<?php file_put_contents($argv[1], json_encode(["stdin" => stream_get_contents(STDIN), "env" => getenv(), "argv" => $argv, "cwd" => getcwd()]));',
            'fail' => '<?php fwrite(STDERR, "boom: bad token\n"); exit(3);',
            'quiet' => '<?php exit(0);',
            'flood' => '<?php for ($i = 0; $i < 2000; $i++) { fwrite(STDOUT, str_repeat("x", 1024)); fwrite(STDERR, "e" . str_repeat("y", 1024)); } exit(($argv[2] ?? "") === "fail" ? 4 : 0);',
            'sleep' => '<?php file_put_contents(dirname(__FILE__) . "/pid", getmypid()); sleep(30);',
            'signal' => '<?php posix_kill(getmypid(), 9); sleep(5);',
            default => throw new \LogicException('No such test script: ' . $name),
        };
    }

    private function secrets(): SecretStore
    {
        return new SecretStore($this->directory . '/secrets.json', new AtomicWriter(), static fn(string $name): false => false);
    }

    /** @param array<string, string> $values */
    private function writeSecrets(array $values): void
    {
        file_put_contents($this->directory . '/secrets.json', json_encode($values, JSON_THROW_ON_ERROR));
        chmod($this->directory . '/secrets.json', 0600);
    }
}
