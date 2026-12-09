<?php

namespace Bayfront\CronScheduler\Tests;

use Bayfront\CronScheduler\Cron;
use Bayfront\CronScheduler\CronException;
use Bayfront\CronScheduler\FilesystemException;
use Bayfront\CronScheduler\LabelExistsException;
use Bayfront\CronScheduler\SyntaxException;
use DateTime;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CronTest extends TestCase
{

    private string $dir;

    private string $lock_dir;

    private DateTime $now;

    protected function setUp(): void
    {

        $this->dir = sys_get_temp_dir() . '/cron-scheduler-tests-' . bin2hex(random_bytes(6));
        $this->lock_dir = $this->dir . '/locks';

        mkdir($this->lock_dir, 0777, true);

        $this->now = new DateTime('2026-01-05 10:30:00'); // Monday

    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    private function removeDir(string $dir): void
    {

        foreach (scandir($dir) ?: [] as $item) {

            if ('.' === $item || '..' === $item) {
                continue;
            }

            $path = $dir . '/' . $item;

            is_dir($path) && !is_link($path) ? $this->removeDir($path) : unlink($path);

        }

        rmdir($dir);

    }

    /**
     * @return list<string>
     */
    private function lockFiles(): array
    {
        return array_map('basename', glob($this->lock_dir . '/*') ?: []);
    }

    private function expression(Cron $cron, string $label): string
    {
        return $cron->getJobs()[$label]['at'];
    }

    /*
     * ############################################################
     * Constructor
     * ############################################################
     */

    public function testConstructorAcceptsWritableDirectory(): void
    {
        $cron = new Cron($this->lock_dir . '/');
        $this->assertSame([], $cron->getJobs());
    }

    public function testConstructorThrowsForMissingDirectory(): void
    {
        $this->expectException(FilesystemException::class);
        new Cron($this->dir . '/missing');
    }

    public function testConstructorThrowsForFile(): void
    {

        $file = $this->dir . '/file';
        touch($file);

        $this->expectException(FilesystemException::class);
        new Cron($file);

    }

    public function testExceptionsExtendCronException(): void
    {
        $this->assertInstanceOf(CronException::class, new FilesystemException());
        $this->assertInstanceOf(CronException::class, new LabelExistsException());
        $this->assertInstanceOf(CronException::class, new SyntaxException());
    }

    /*
     * ############################################################
     * Adding jobs
     * ############################################################
     */

    public function testJobsAreAddedWithNormalizedLabels(): void
    {

        $cron = new Cron();

        $cron->raw('Raw Job', 'echo raw')
            ->php('PHP job', '/path/to/file.php')
            ->call('call_job', 'strtoupper', ['a']);

        $jobs = $cron->getJobs();

        $this->assertSame(['raw-job', 'php-job', 'call-job'], array_keys($jobs));
        $this->assertSame(['raw' => 'echo raw', 'at' => '* * * * *'], $jobs['raw-job']);
        $this->assertSame(['php' => '/path/to/file.php', 'at' => '* * * * *'], $jobs['php-job']);
        $this->assertSame(['a'], $jobs['call-job']['params'] ?? NULL);

    }

    /**
     * @return array<string, array{string}>
     */
    public static function addMethodProvider(): array
    {
        return [
            'raw' => ['raw'],
            'php' => ['php'],
            'call' => ['call'],
        ];
    }

    /**
     * @dataProvider addMethodProvider
     */
    public function testDuplicateLabelThrows(string $method): void
    {

        $cron = new Cron();
        $cron->raw('My Job', 'echo');

        $this->expectException(LabelExistsException::class);

        match ($method) {
            'raw' => $cron->raw('my-job', 'echo'),
            'php' => $cron->php('my-job', 'file.php'),
            default => $cron->call('my-job', 'time'),
        };

    }

    public function testModifiersWithoutJobDoNotCreateJobs(): void
    {

        $cron = new Cron();

        $cron->at('0 0 * * *')
            ->always()
            ->saveOutput($this->dir . '/out.log')
            ->when('is_bool', [true])
            ->everyMinutes(5)
            ->daily('10:00')
            ->december(25);

        $this->assertSame([], $cron->getJobs());

    }

    public function testModifiersApplyToLastJob(): void
    {

        $cron = new Cron();

        $cron->call('first', 'time')
            ->call('second', 'time')->always()->saveOutput('out.log')->when('is_bool', [true]);

        $jobs = $cron->getJobs();

        $this->assertArrayNotHasKey('always', $jobs['first']);
        $this->assertTrue($jobs['second']['always'] ?? false);
        $this->assertSame('out.log', $jobs['second']['file'] ?? NULL);
        $this->assertSame([true], $jobs['second']['when_params'] ?? NULL);

    }

    /*
     * ############################################################
     * Schedules
     * ############################################################
     */

    /**
     * @return array<string, array{callable(Cron): Cron, string}>
     */
    public static function scheduleProvider(): array
    {
        return [
            'at' => [fn(Cron $c) => $c->at('5 4 * * 1'), '5 4 * * 1'],
            'everyMinutes' => [fn(Cron $c) => $c->everyMinutes(15), '*/15 * * * *'],
            'everyMinutes zero' => [fn(Cron $c) => $c->everyMinutes(0), '*/1 * * * *'],
            'hourly' => [fn(Cron $c) => $c->hourly(30), '30 * * * *'],
            'everyHours' => [fn(Cron $c) => $c->everyHours(6), '0 */6 * * *'],
            'everyHours zero' => [fn(Cron $c) => $c->everyHours(0), '0 */1 * * *'],
            'daily default' => [fn(Cron $c) => $c->daily(), '0 0 * * *'],
            'daily' => [fn(Cron $c) => $c->daily('13:45'), '45 13 * * *'],
            'daily leading zeros' => [fn(Cron $c) => $c->daily('09:05'), '5 9 * * *'],
            'daily whitespace' => [fn(Cron $c) => $c->daily(' 9:30 '), '30 9 * * *'],
            'weekly' => [fn(Cron $c) => $c->weekly(3, '8:15'), '15 8 * * 3'],
            'monthly' => [fn(Cron $c) => $c->monthly(15, '12:00'), '0 12 15 * *'],
            'everyMonths' => [fn(Cron $c) => $c->everyMonths(3, '6:30'), '30 6 1 */3 *'],
            'annually' => [fn(Cron $c) => $c->annually(7, 4, '20:00'), '0 20 4 7 *'],
            'sunday' => [fn(Cron $c) => $c->sunday('1:00'), '0 1 * * 0'],
            'monday' => [fn(Cron $c) => $c->monday('1:00'), '0 1 * * 1'],
            'tuesday' => [fn(Cron $c) => $c->tuesday('1:00'), '0 1 * * 2'],
            'wednesday' => [fn(Cron $c) => $c->wednesday('1:00'), '0 1 * * 3'],
            'thursday' => [fn(Cron $c) => $c->thursday('1:00'), '0 1 * * 4'],
            'friday' => [fn(Cron $c) => $c->friday('1:00'), '0 1 * * 5'],
            'saturday' => [fn(Cron $c) => $c->saturday('1:00'), '0 1 * * 6'],
            'january' => [fn(Cron $c) => $c->january(2, '3:04'), '4 3 2 1 *'],
            'february' => [fn(Cron $c) => $c->february(2, '3:04'), '4 3 2 2 *'],
            'march' => [fn(Cron $c) => $c->march(2, '3:04'), '4 3 2 3 *'],
            'april' => [fn(Cron $c) => $c->april(2, '3:04'), '4 3 2 4 *'],
            'may' => [fn(Cron $c) => $c->may(2, '3:04'), '4 3 2 5 *'],
            'june' => [fn(Cron $c) => $c->june(2, '3:04'), '4 3 2 6 *'],
            'july' => [fn(Cron $c) => $c->july(2, '3:04'), '4 3 2 7 *'],
            'august' => [fn(Cron $c) => $c->august(2, '3:04'), '4 3 2 8 *'],
            'september' => [fn(Cron $c) => $c->september(2, '3:04'), '4 3 2 9 *'],
            'october' => [fn(Cron $c) => $c->october(2, '3:04'), '4 3 2 10 *'],
            'november' => [fn(Cron $c) => $c->november(2, '3:04'), '4 3 2 11 *'],
            'december' => [fn(Cron $c) => $c->december(25), '0 0 25 12 *'],
        ];
    }

    /**
     * @dataProvider scheduleProvider
     *
     * @param callable(Cron): Cron $schedule
     */
    public function testSchedules(callable $schedule, string $expected): void
    {

        $cron = new Cron();
        $schedule($cron->call('job', 'time'));

        $this->assertSame($expected, $this->expression($cron, 'job'));

    }

    /**
     * @return array<string, array{callable(Cron): Cron}>
     */
    public static function invalidScheduleProvider(): array
    {
        return [
            'everyMinutes too large' => [fn(Cron $c) => $c->everyMinutes(60)],
            'hourly negative' => [fn(Cron $c) => $c->hourly(-1)],
            'everyHours too large' => [fn(Cron $c) => $c->everyHours(24)],
            'daily no colon' => [fn(Cron $c) => $c->daily('1000')],
            'daily hour too large' => [fn(Cron $c) => $c->daily('24:00')],
            'daily minute too large' => [fn(Cron $c) => $c->daily('10:60')],
            'daily text' => [fn(Cron $c) => $c->daily('noon:00')],
            'daily decimal' => [fn(Cron $c) => $c->daily('1.5:00')],
            'daily exponent' => [fn(Cron $c) => $c->daily('1e1:00')],
            'weekly too large' => [fn(Cron $c) => $c->weekly(7)],
            'monthly zero' => [fn(Cron $c) => $c->monthly(0)],
            'monthly too large' => [fn(Cron $c) => $c->monthly(32)],
            'everyMonths zero' => [fn(Cron $c) => $c->everyMonths(0)],
            'annually month too large' => [fn(Cron $c) => $c->annually(13)],
            'january day zero' => [fn(Cron $c) => $c->january(0)],
            'friday invalid time' => [fn(Cron $c) => $c->friday('25:00')],
        ];
    }

    /**
     * @dataProvider invalidScheduleProvider
     *
     * @param callable(Cron): Cron $schedule
     */
    public function testInvalidSchedulesThrow(callable $schedule): void
    {

        $cron = new Cron();
        $cron->call('job', 'time');

        $this->expectException(SyntaxException::class);
        $schedule($cron);

    }

    /*
     * ############################################################
     * Dates
     * ############################################################
     */

    public function testNextAndPreviousDatesUseOriginalOrNormalizedLabel(): void
    {

        $cron = new Cron();
        $cron->call('My Job', 'time')->daily('00:00');

        foreach (['My Job', 'my-job'] as $label) {
            $this->assertStringEndsWith('00:00:00', $cron->getNextDate($label));
            $this->assertStringEndsWith('00:00:00', $cron->getPreviousDate($label));
        }

        $this->assertSame('00', $cron->getNextDate('my-job', 'i'));

    }

    public function testNextDateThrowsForUnknownLabel(): void
    {
        $this->expectException(LabelExistsException::class);
        (new Cron())->getNextDate('missing');
    }

    public function testPreviousDateThrowsForUnknownLabel(): void
    {
        $this->expectException(LabelExistsException::class);
        (new Cron())->getPreviousDate('missing');
    }

    public function testNextDateThrowsForInvalidExpression(): void
    {

        $cron = new Cron();
        $cron->call('job', 'time')->at('invalid');

        $this->expectException(SyntaxException::class);
        $cron->getNextDate('job');

    }

    public function testPreviousDateThrowsForInvalidExpression(): void
    {

        $cron = new Cron();
        $cron->call('job', 'time')->at('invalid');

        $this->expectException(SyntaxException::class);
        $cron->getPreviousDate('job');

    }

    /*
     * ############################################################
     * Running jobs
     * ############################################################
     */

    public function testRunOnlyRunsDueJobs(): void
    {

        $ran = [];

        $cron = new Cron();

        $cron->call('due', function () use (&$ran) {
            $ran[] = 'due';
        })->daily('10:30');

        $cron->call('not-due', function () use (&$ran) {
            $ran[] = 'not-due';
        })->daily('10:31');

        $result = $cron->run($this->now);

        $this->assertSame(['due'], $ran);
        $this->assertSame(1, $result['count']);
        $this->assertSame(['due'], array_keys($result['jobs']));
        $this->assertSame(['start', 'end', 'elapsed', 'output'], array_keys($result['jobs']['due']));
        $this->assertSame(['jobs', 'start', 'end', 'elapsed', 'count'], array_keys($result));

    }

    public function testRunAcceptsTimeString(): void
    {

        $cron = new Cron();
        $cron->call('job', 'time')->daily('10:30');

        $this->assertSame(1, $cron->run('2026-01-05 10:30:00')['count']);
        $this->assertSame(0, $cron->run('2026-01-05 10:31:00')['count']);

    }

    public function testCallablesReceiveParametersAndEchoedOutputIsCaptured(): void
    {

        $cron = new Cron();

        $cron->call('job', function (string $a, string $b) {
            echo $a . $b;
            return 'ignored';
        }, ['x', 'y']);

        $this->assertSame('xy', $cron->run($this->now)['jobs']['job']['output']);

    }

    public function testRawCommandOutputIsCaptured(): void
    {

        $cron = new Cron();
        $cron->raw('job', 'echo hello');

        $this->assertSame("hello\n", $cron->run($this->now)['jobs']['job']['output']);

    }

    public function testPhpFileOutputIsCaptured(): void
    {

        $file = $this->dir . '/job.php';
        file_put_contents($file, '<?php echo "from php";');

        $cron = new Cron(NULL, $this->dir . '/out.log');
        $cron->php('job', $file);

        $this->assertSame('from php', $cron->run($this->now)['jobs']['job']['output']);
        $this->assertSame('from php', file_get_contents($this->dir . '/out.log'));

    }

    public function testWhenConditionControlsRun(): void
    {

        $cron = new Cron($this->lock_dir);

        $cron->call('skipped', 'time')->when(fn(int $v) => $v === 2, [1]);
        $cron->call('truthy-is-not-true', 'time')->when(fn() => 1);
        $cron->call('runs', 'time')->when(fn(int $v) => $v === 2, [2]);

        $this->assertSame(['runs'], array_keys($cron->run($this->now)['jobs']));
        $this->assertSame([], $this->lockFiles());

    }

    /*
     * ############################################################
     * Output files
     * ############################################################
     */

    public function testOutputIsAppendedToDefaultFile(): void
    {

        $file = $this->dir . '/new/dir/out.log';

        $cron = new Cron(NULL, $file);
        $cron->call('a', function () {
            echo 'A';
        });
        $cron->call('silent', 'time');

        $cron->run($this->now);
        $cron->run($this->now);

        $this->assertSame('AA', file_get_contents($file));

    }

    public function testJobOutputFileDoesNotLeakToLaterJobs(): void
    {

        $cron = new Cron();

        $cron->call('first', function () {
            echo 'A';
        })->saveOutput($this->dir . '/a.log');

        $cron->call('second', function () {
            echo 'B';
        });

        $cron->run($this->now);

        $this->assertSame('A', file_get_contents($this->dir . '/a.log'));

    }

    public function testJobOutputFileOverridesDefaultFile(): void
    {

        $cron = new Cron(NULL, $this->dir . '/default.log');

        $cron->call('first', function () {
            echo 'A';
        })->saveOutput($this->dir . '/a.log');

        $cron->call('second', function () {
            echo 'B';
        });

        $cron->run($this->now);

        $this->assertSame('A', file_get_contents($this->dir . '/a.log'));
        $this->assertSame('B', file_get_contents($this->dir . '/default.log'));

    }

    public function testOutputFileWhoseDirectoryMatchesItsName(): void
    {

        $file = $this->dir . '/logs/logs';

        $cron = new Cron();
        $cron->call('job', function () {
            echo 'A';
        })->saveOutput($file);

        $cron->run($this->now);

        $this->assertSame('A', file_get_contents($file));

    }

    public function testRelativeOutputFileWithoutDirectory(): void
    {

        $cwd = getcwd();
        chdir($this->dir);

        try {

            $cron = new Cron();
            $cron->call('job', function () {
                echo 'A';
            })->saveOutput('relative.log');

            $cron->run($this->now);

        } finally {

            if (false !== $cwd) {
                chdir($cwd);
            }

        }

        $this->assertSame('A', file_get_contents($this->dir . '/relative.log'));

    }

    public function testUnwritableOutputFileThrows(): void
    {

        $cron = new Cron();
        $cron->call('job', function () {
            echo 'A';
        })->saveOutput($this->dir); // A directory

        $this->expectException(FilesystemException::class);
        $cron->run($this->now);

    }

    /*
     * ############################################################
     * Lock files
     * ############################################################
     */

    public function testLockFileExistsWhileJobRunsAndIsRemovedAfter(): void
    {

        $seen = [];

        $cron = new Cron($this->lock_dir);
        $cron->call('My Job', function () use (&$seen) {
            $seen = $this->lockFiles();
        });

        $cron->run($this->now);

        $this->assertSame(['cron-my-job.lock'], $seen);
        $this->assertSame([], $this->lockFiles());

    }

    public function testLockedJobIsSkipped(): void
    {

        $file = $this->lock_dir . '/cron-job.lock';
        $handle = fopen($file, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX));

        try {

            $cron = new Cron($this->lock_dir);
            $cron->call('job', 'time');
            $cron->call('other', 'time');

            $this->assertSame(['other'], array_keys($cron->run($this->now)['jobs']));
            $this->assertFileExists($file);

        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

    }

    public function testAlwaysJobIgnoresLock(): void
    {

        $file = $this->lock_dir . '/cron-job.lock';
        $handle = fopen($file, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX));

        try {

            $cron = new Cron($this->lock_dir);
            $cron->call('job', 'time')->always();

            $this->assertSame(1, $cron->run($this->now)['count']);
            $this->assertFileExists($file); // Not touched

        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

    }

    public function testStaleLockFileDoesNotBlockJob(): void
    {

        touch($this->lock_dir . '/cron-job.lock'); // Left by a process which ended unexpectedly

        $cron = new Cron($this->lock_dir);
        $cron->call('job', 'time');

        $this->assertSame(1, $cron->run($this->now)['count']);
        $this->assertSame([], $this->lockFiles());

    }

    public function testSymbolicLinkLockFileIsNeverFollowed(): void
    {

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Symbolic links are not reliable on Windows');
        }

        $target = $this->dir . '/target';
        file_put_contents($target, 'keep');
        symlink($target, $this->lock_dir . '/cron-job.lock');

        $cron = new Cron($this->lock_dir);
        $cron->call('job', 'time');

        $this->assertSame(0, $cron->run($this->now)['count']);
        $this->assertSame('keep', file_get_contents($target));

    }

    public function testJobExceptionIsRethrownAndLocksAreRemoved(): void
    {

        $this->expectOutputString('partial');

        $level = ob_get_level();

        $cron = new Cron($this->lock_dir);
        $cron->call('boom', function () {
            echo 'partial';
            throw new RuntimeException('Job failed');
        });
        $cron->call('later', 'time');

        try {
            $cron->run($this->now);
            $this->fail('Exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Job failed', $e->getMessage());
        }

        $this->assertSame($level, ob_get_level());
        $this->assertSame([], $this->lockFiles());

    }

    public function testJobsRunAgainAfterException(): void
    {

        $failing = new Cron($this->lock_dir);
        $failing->call('boom', function () {
            throw new RuntimeException('Job failed');
        });
        $failing->call('later', 'time');

        try {
            $failing->run($this->now);
            $this->fail('Exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Job failed', $e->getMessage());
        }

        $cron = new Cron($this->lock_dir);
        $cron->call('boom', 'time');
        $cron->call('later', 'time');

        $this->assertSame(['boom', 'later'], array_keys($cron->run($this->now)['jobs']));

    }

    public function testWhenExceptionIsRethrownAndLocksAreRemoved(): void
    {

        $cron = new Cron($this->lock_dir);
        $cron->call('first', 'time');
        $cron->call('second', 'time')->when(function () {
            throw new RuntimeException('Condition failed');
        });

        try {
            $cron->run($this->now);
            $this->fail('Exception was not thrown');
        } catch (RuntimeException $e) {
            $this->assertSame('Condition failed', $e->getMessage());
        }

        $this->assertSame([], $this->lockFiles());

    }

    public function testInvalidExpressionThrowsInvalidArgumentExceptionWithoutLeavingLocks(): void
    {

        $cron = new Cron($this->lock_dir);
        $cron->call('good', 'time');
        $cron->call('bad', 'time')->at('invalid');

        try {
            $cron->run($this->now);
            $this->fail('Exception was not thrown');
        } catch (InvalidArgumentException) {
            $this->assertSame([], $this->lockFiles());
        }

    }

}
