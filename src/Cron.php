<?php

namespace Bayfront\CronScheduler;

use Bayfront\StringHelpers\Str;
use Cron\CronExpression;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;
use Throwable;

/**
 * @phpstan-type Job array{
 *     at: string,
 *     raw?: string,
 *     php?: string,
 *     call?: callable,
 *     params?: array<int|string, mixed>,
 *     always?: bool,
 *     file?: string,
 *     when?: callable,
 *     when_params?: array<int|string, mixed>
 * }
 * @phpstan-type JobResult array{start: int, end: int, elapsed: int, output: string}
 * @phpstan-type RunResult array{jobs: array<int|string, JobResult>, start: int, end: int, elapsed: int, count: int}
 */
class Cron
{

    protected ?string $lock_file_path; // Path to directory in which to save lock files.

    protected ?string $output_file; // File to save output.

    /**
     * Scheduled cron jobs.
     *
     * @var array<int|string, Job>
     */
    protected array $jobs = [];

    /**
     * Lock file handles held by the current run, keyed by job label.
     *
     * @var array<int|string, resource>
     */
    private array $locks = [];

    /**
     * Cron constructor.
     *
     * @param string|null $lock_file_path (Storage path for lock files)
     * @param string|null $output_file (File to save output from jobs)
     *
     * @throws FilesystemException
     */

    public function __construct(?string $lock_file_path = NULL, ?string $output_file = NULL)
    {

        if (NULL !== $lock_file_path) {

            $lock_file_path = rtrim($lock_file_path, '/');

            if (!is_dir($lock_file_path) || !is_writable($lock_file_path)) {
                throw new FilesystemException('Lock file path is not a writable directory: ' . $lock_file_path);
            }

        }

        $this->lock_file_path = $lock_file_path;

        $this->output_file = $output_file;

    }

    /**
     * Return scheduled cron jobs.
     *
     * @return array<int|string, Job>
     */

    public function getJobs(): array
    {
        return $this->jobs;
    }

    /**
     * Get previous date a given job was scheduled to run.
     *
     * @param string $label
     * @param string $date_format (Date format to return)
     *
     * See: https://www.php.net/manual/en/datetime.format.php
     *
     * @return string
     *
     * @throws LabelExistsException
     * @throws SyntaxException
     */

    public function getPreviousDate(string $label, string $date_format = 'Y-m-d H:i:s'): string
    {

        $at = $this->_getJobExpression($label);

        if (NULL === $at) {
            throw new LabelExistsException('Unable to get previous date (' . $label . '): Label not found');
        }

        try {

            return (new CronExpression($at))->getPreviousRunDate()->format($date_format);

        } catch (Exception $e) {
            throw new SyntaxException('CronExpression error: ' . $e->getMessage(), 0, $e);
        }

    }

    /**
     * Get next date a given job is scheduled to run.
     *
     * See: https://www.php.net/manual/en/datetime.format.php
     *
     * @param string $label
     * @param string $date_format (Date format to return)
     *
     * @return string
     *
     * @throws LabelExistsException
     * @throws SyntaxException
     */

    public function getNextDate(string $label, string $date_format = 'Y-m-d H:i:s'): string
    {

        $at = $this->_getJobExpression($label);

        if (NULL === $at) {
            throw new LabelExistsException('Unable to get next date (' . $label . '): Label not found');
        }

        try {

            return (new CronExpression($at))->getNextRunDate()->format($date_format);

        } catch (Exception $e) {
            throw new SyntaxException('CronExpression error: ' . $e->getMessage(), 0, $e);
        }

    }

    /**
     * Return the cron expression of a job, or NULL if the job does not exist.
     *
     * The label is normalized in the same way as when the job was added.
     *
     * @param string $label
     *
     * @return string|null
     */

    private function _getJobExpression(string $label): ?string
    {
        return $this->jobs[$this->_normalizeLabel($label)]['at'] ?? NULL;
    }

    /**
     * Normalize a job label.
     *
     * @param string $label
     *
     * @return string
     */

    private function _normalizeLabel(string $label): string
    {
        return Str::kebabCase($label, true);
    }

    /**
     * Return full path of lock file filename.
     *
     * Labels are already normalized when the job is added.
     *
     * @param int|string $label
     *
     * @return string
     */

    private function _getFullFilename(int|string $label): string
    {
        return $this->lock_file_path . '/cron-' . $label . '.lock';
    }

    /**
     * Ensure a directory exists, creating it if needed.
     *
     * Failure is not reported here: the subsequent write fails and is reported instead.
     *
     * @param string $dir
     *
     * @return void
     */

    private function _ensureDir(string $dir): void
    {

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

    }

    /**
     * Acquire an exclusive lock for a job.
     *
     * The lock is held with flock() for as long as the job runs,
     * so it is released by the operating system if the process ends unexpectedly.
     *
     * @param int|string $label
     *
     * @return bool (FALSE if the job is locked by another process)
     *
     * @throws FilesystemException
     */

    private function _acquireLock(int|string $label): bool
    {

        $file = $this->_getFullFilename($label);

        if (is_link($file)) { // Never follow a symbolic link
            return false;
        }

        $this->_ensureDir(dirname($file));

        $created = !file_exists($file);

        $handle = @fopen($file, 'c'); // Create if needed, never truncate

        if (false === $handle) {
            throw new FilesystemException('Unable to create lock file');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) { // Previous execution still in progress
            fclose($handle);
            return false;
        }

        /*
         * Ensure the locked file is still the file at this path.
         * It may have been removed by the process which held the lock before,
         * or replaced with a symbolic link.
         */

        clearstatcache(true, $file);

        $path_stat = @lstat($file);
        $handle_stat = fstat($handle);

        if (false === $path_stat
            || false === $handle_stat
            || $path_stat['ino'] !== $handle_stat['ino']
            || $path_stat['dev'] !== $handle_stat['dev']) {

            flock($handle, LOCK_UN);
            fclose($handle);
            return false;

        }

        if ($created) {
            @chmod($file, 0664);
        }

        $this->locks[$label] = $handle;

        return true;

    }

    /**
     * Release the lock for a job and remove its lock file.
     *
     * @param int|string $label
     * @param bool $throw (Throw an exception if the lock file cannot be removed)
     *
     * @return void
     *
     * @throws FilesystemException
     */

    private function _releaseLock(int|string $label, bool $throw = true): void
    {

        if (!isset($this->locks[$label])) {
            return;
        }

        $handle = $this->locks[$label];

        unset($this->locks[$label]);

        $file = $this->_getFullFilename($label);

        // Remove while still locked, so no other process can lock a file which is being removed

        $removed = @unlink($file);

        flock($handle, LOCK_UN);
        fclose($handle);

        if (!$removed) { // Some platforms cannot remove a file which is open
            $removed = @unlink($file);
        }

        if (!$removed && $throw) {

            clearstatcache(true, $file);

            if (file_exists($file)) {
                throw new FilesystemException('Unable to remove lock file');
            }

        }

    }

    /**
     * Release every lock still held, without throwing.
     *
     * @return void
     */

    private function _releaseAllLocks(): void
    {

        foreach (array_keys($this->locks) as $label) {

            try {
                $this->_releaseLock($label, false);
            } catch (Throwable) {
                // Never replace an exception which is already being thrown
            }

        }

    }

    /**
     * Checks if job is due.
     *
     * @param DateTimeInterface|string $current_time
     * @param string $at
     *
     * @return bool
     *
     * @throws InvalidArgumentException
     */

    private function _jobIsDue(DateTimeInterface|string $current_time, string $at): bool
    {
        return (new CronExpression($at))->isDue($current_time);
    }

    /**
     * Returns the last added key to the jobs array.
     *
     * @return int|string|null
     */

    private function _thisJobKey(): int|string|null
    {
        return array_key_last($this->jobs);
    }

    /**
     * Set the schedule of the last added job.
     *
     * Does nothing if no job has been added.
     *
     * @param string $at
     *
     * @return self
     */

    private function _setSchedule(string $at): self
    {

        $key = $this->_thisJobKey();

        if (NULL !== $key) {
            $this->jobs[$key]['at'] = $at;
        }

        return $this;

    }

    /**
     * Formats a hh:mm time format to array
     *
     * @param string $time
     *
     * @return array{hour: int|string, minute: int|string}
     *
     * @throws SyntaxException
     */

    private function _timeToArray(string $time): array
    {

        $time = explode(':', $time, 2);

        if (!isset($time[1])) {
            throw new SyntaxException('Invalid time format');
        }

        $return = [
            'hour' => ltrim(trim($time[0]), '0'),
            'minute' => ltrim(trim($time[1]), '0')
        ];

        foreach ($return as $k => $v) {

            /*
             * ltrim() would have removed both zeros for 00,
             * but one must be kept.
             */

            if ($v === '') {
                $return[$k] = 0;
            }

        }

        return $return;

    }

    /**
     * Validates correct format of cron range.
     *
     * @param int|string $value
     * @param int $min
     * @param int $max
     *
     * @return int|string
     *
     * @throws SyntaxException
     */

    private function _validateCronRange(int|string $value, int $min, int $max): int|string
    {

        if ($value === '*') {
            return '*';
        }

        if (is_string($value) && ctype_digit($value)) {
            $value = (int)$value;
        }

        if (!is_int($value) || $value < $min || $value > $max) {
            throw new SyntaxException('Invalid cron value (' . $value . '): value must be either "*" or between ' . $min . ' and ' . $max);
        }

        return $value;

    }

    /**
     * Validates correct format of cron values
     *
     * @param int|string $minute ("*" or numeric value)
     * @param int|string $hour ("*" or numeric value)
     * @param int|string $day ("*" or numeric value)
     * @param int|string $month ("*" or numeric value)
     * @param int|string $weekday ("*" or numeric value)
     *
     * @return array{minute: int|string, hour: int|string, day: int|string, month: int|string, weekday: int|string}
     *
     * @throws SyntaxException
     */

    private function _validateCronSequence(int|string $minute = '*', int|string $hour = '*', int|string $day = '*', int|string $month = '*', int|string $weekday = '*'): array
    {

        return [
            'minute' => $this->_validateCronRange($minute, 0, 59),
            'hour' => $this->_validateCronRange($hour, 0, 23),
            'day' => $this->_validateCronRange($day, 1, 31),
            'month' => $this->_validateCronRange($month, 1, 12),
            'weekday' => $this->_validateCronRange($weekday, 0, 6),
        ];

    }

    /**
     * Saves job output to file.
     *
     * @param string $output
     * @param string $file
     *
     * @return void
     *
     * @throws FilesystemException
     */

    private function _saveOutputToFile(string $output, string $file): void
    {

        $this->_ensureDir(dirname($file));

        $created = !file_exists($file);

        if (false === @file_put_contents($file, $output, FILE_APPEND | LOCK_EX)) {
            throw new FilesystemException('Unable to save output to file (' . $file . ')');
        }

        if ($created) {
            @chmod($file, 0664);
        }

    }

    /**
     * Run a shell command, echoing its output so it is captured with the job's output.
     *
     * @param string $command
     *
     * @return void
     */

    private function _runCommand(string $command): void
    {

        $result = shell_exec(escapeshellcmd($command));

        if (is_string($result)) {
            echo $result;
        }

    }

    /**
     * Run a single job and return its output.
     *
     * If the job throws, its output is flushed (as it would be at the end of the script)
     * and the exception is rethrown unchanged.
     *
     * @param Job $job
     *
     * @return string
     */

    private function _runJob(array $job): string
    {

        $level = ob_get_level();

        ob_start(); // Turn on output buffering

        try {

            if (isset($job['call'])) { // If a callable

                call_user_func_array($job['call'], $job['params'] ?? []);

            } else if (isset($job['php'])) {

                $this->_runCommand('php ' . $job['php']);

            } else if (isset($job['raw'])) {

                $this->_runCommand($job['raw']);

            }

        } catch (Throwable $e) {

            while (ob_get_level() > $level) {
                ob_end_flush();
            }

            throw $e;

        }

        while (ob_get_level() > $level + 1) { // Close any buffers left open by the job
            ob_end_flush();
        }

        $output = ob_get_level() > $level ? ob_get_clean() : false;

        return is_string($output) ? $output : '';

    }

    /**
     * Runs all queued jobs that are due.
     *
     * @param DateTimeInterface|string $current_time (Override current time by passing a DateTime instance with a
     *     defined time)
     *
     * @return RunResult (Array of data relating to the completed jobs)
     *
     * @throws FilesystemException
     * @throws InvalidArgumentException (Invalid cron expression)
     */

    public function run(DateTimeInterface|string $current_time = 'now'): array
    {

        $start = time();
        $results = [];

        /*
         * Due jobs will be saved to this array before they are ran.
         * Then, each job on this array will be run.
         *
         * This prevents issues from occurring where a job may take some time to complete,
         * and by the time it completes, the next job is no longer "due".
         */

        $jobs_to_run = [];

        try {

            foreach ($this->jobs as $label => $job) {

                if (!$this->_jobIsDue($current_time, $job['at'])) {
                    continue;
                }

                if (NULL !== $this->lock_file_path
                    && !isset($job['always'])
                    && !$this->_acquireLock($label)) {

                    continue; // Previous execution still in progress

                }

                if (isset($job['when'])
                    && true !== call_user_func_array($job['when'], $job['when_params'] ?? [])) {

                    $this->_releaseLock($label);

                    continue; // Iterate to next job if not true

                }

                $jobs_to_run[$label] = $job;

            }

            foreach ($jobs_to_run as $label => $job) { // For each due job

                $job_start = time();

                $output = $this->_runJob($job);

                $this->_releaseLock($label);

                // Save output to file

                $file = $job['file'] ?? $this->output_file;

                if (NULL !== $file && $output !== '') { // If any output to save
                    $this->_saveOutputToFile($output, $file);
                }

                $job_end = time();

                $results[$label] = [
                    'start' => $job_start,
                    'end' => $job_end,
                    'elapsed' => $job_end - $job_start,
                    'output' => $output
                ];

            }

        } finally {
            $this->_releaseAllLocks(); // Only holds locks if an exception was thrown
        }

        $run_end = time();

        return [
            'jobs' => $results,
            'start' => $start,
            'end' => $run_end,
            'elapsed' => $run_end - $start,
            'count' => count($jobs_to_run)
        ];

    }

    /**
     * Adds a raw command as a job.
     *
     * By default, the job will run every minute.
     *
     * @param string $label (Unique label to assign to this job)
     * @param string $command
     *
     * @return self
     *
     * @throws LabelExistsException
     */

    public function raw(string $label, string $command): self
    {

        $label = $this->_normalizeLabel($label);

        if (isset($this->jobs[$label])) {
            throw new LabelExistsException('Unable to add job (' . $label . '): label already exists');
        }

        $this->jobs[$label] = [
            'raw' => $command,
            'at' => '* * * * *'
        ];

        return $this;

    }

    /**
     * Adds a php file as a job.
     *
     * By default, the job will run every minute.
     *
     * @param string $label (Unique label to assign to this job)
     * @param string $file (Full path to file)
     *
     * @return self
     *
     * @throws LabelExistsException
     */

    public function php(string $label, string $file): self
    {

        $label = $this->_normalizeLabel($label);

        if (isset($this->jobs[$label])) {
            throw new LabelExistsException('Unable to add job (' . $label . '): label already exists');
        }

        $this->jobs[$label] = [
            'php' => $file,
            'at' => '* * * * *'
        ];

        return $this;

    }

    /**
     * Adds a callable function as a job.
     *
     * NOTE: Output which is echoed by the function is captured. Values returned by the function are ignored.
     *
     * By default, the job will run every minute.
     *
     * @param string $label (Unique label to assign to this job)
     * @param callable $callable
     * @param array<int|string, mixed> $params (Parameters to pass to the callable)
     *
     * @return self
     *
     * @throws LabelExistsException
     */

    public function call(string $label, callable $callable, array $params = []): self
    {

        $label = $this->_normalizeLabel($label);

        if (isset($this->jobs[$label])) {
            throw new LabelExistsException('Unable to add job (' . $label . '): label already exists');
        }

        $this->jobs[$label] = [
            'call' => $callable,
            'params' => $params,
            'at' => '* * * * *'
        ];

        return $this;

    }

    /**
     * Always run job, even if previous execution is still in progress.
     *
     * This prevents a lock file from being created for this job.
     *
     * @return self
     */

    public function always(): self
    {

        $key = $this->_thisJobKey();

        if (NULL !== $key) {
            $this->jobs[$key]['always'] = true;
        }

        return $this;

    }

    /**
     * Save the output of the last ran job to a given file.
     *
     * This will override $output_file, if specified in the constructor.
     *
     * @param string $output_file
     *
     * @return self
     */

    public function saveOutput(string $output_file): self
    {

        $key = $this->_thisJobKey();

        if (NULL !== $key) {
            $this->jobs[$key]['file'] = $output_file;
        }

        return $this;

    }

    /**
     * Add a condition for the job to run, even if it is due.
     *
     * The job will only run if the return value of $callable is TRUE.
     *
     * @param callable $callable
     * @param array<int|string, mixed> $params
     *
     * @return self
     */

    public function when(callable $callable, array $params = []): self
    {

        $key = $this->_thisJobKey();

        if (NULL !== $key) {
            $job = $this->jobs[$key];
            $job['when'] = $callable;
            $job['when_params'] = $params;
            $this->jobs[$key] = $job;
        }

        return $this;

    }

    /**
     * Schedule job to run using a valid cron expression.
     *
     * @param string $at
     *
     * @return self
     */

    public function at(string $at): self
    {

        return $this->_setSchedule($at);

    }

    /**
     * Schedule job to run every x number of minutes.
     *
     * @param int $minutes
     *
     * @return self
     *
     * @throws SyntaxException
     */


    public function everyMinutes(int $minutes = 1): self
    {

        $c = $this->_validateCronSequence($minutes);

        if ($c['minute'] < 1) {
            $c['minute'] = 1;
        }

        return $this->_setSchedule('*/' . $c['minute'] . ' * * * *');

    }

    /**
     * Schedule job to run on a given minute of every hour.
     *
     * @param int $minute
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function hourly(int $minute = 0): self
    {

        $c = $this->_validateCronSequence($minute);

        return $this->_setSchedule($c['minute'] . ' * * * *');

    }

    /**
     * Schedule job to run on the hour every x number of hours.
     *
     * @param int $hours
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function everyHours(int $hours = 1): self
    {

        $c = $this->_validateCronSequence('*', $hours);

        if ($c['hour'] < 1) {
            $c['hour'] = 1;
        }

        return $this->_setSchedule('0 */' . $c['hour'] . ' * * *');

    }

    /**
     * Schedule job to run at a given time of every day.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function daily(string $time = '00:00'): self
    {

        $time = $this->_timeToArray($time);

        $c = $this->_validateCronSequence($time['minute'], $time['hour']);

        return $this->_setSchedule($c['minute'] . ' ' . $c['hour'] . ' * * *');

    }

    /**
     * Schedule job to run on a given weekday and time of every week.
     *
     * @param int $weekday (0-6 as Sunday-Saturday)
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function weekly(int $weekday = 0, string $time = '00:00'): self
    {

        $time = $this->_timeToArray($time);

        $c = $this->_validateCronSequence($time['minute'], $time['hour'], '*', '*', $weekday);

        return $this->_setSchedule($c['minute'] . ' ' . $c['hour'] . ' * * ' . $c['weekday']);

    }

    /**
     * Schedule job to run on a given day and time of every month.
     *
     * @param int $day (1-31 as day of the month)
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function monthly(int $day = 1, string $time = '00:00'): self
    {

        $time = $this->_timeToArray($time);

        $c = $this->_validateCronSequence($time['minute'], $time['hour'], $day);

        return $this->_setSchedule($c['minute'] . ' ' . $c['hour'] . ' ' . $c['day'] . ' * *');

    }

    /**
     * Schedule job to run at a given time on the first day every x number of months.
     *
     * @param int $months
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function everyMonths(int $months = 1, string $time = '00:00'): self
    {

        $time = $this->_timeToArray($time);

        $c = $this->_validateCronSequence($time['minute'], $time['hour'], '*', $months);

        return $this->_setSchedule($c['minute'] . ' ' . $c['hour'] . ' 1 */' . $c['month'] . ' *');

    }

    /**
     * Schedule job to run on a given month, day and time each year.
     *
     * @param int $month
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function annually(int $month = 1, int $day = 1, string $time = '00:00'): self
    {

        $time = $this->_timeToArray($time);

        $c = $this->_validateCronSequence($time['minute'], $time['hour'], $day, $month);

        return $this->_setSchedule($c['minute'] . ' ' . $c['hour'] . ' ' . $c['day'] . ' ' . $c['month'] . ' *');

    }

    /**
     * Schedule job to run at a given time every Sunday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function sunday(string $time = '00:00'): self
    {
        return $this->weekly(0, $time);
    }

    /**
     * Schedule job to run at a given time every Monday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function monday(string $time = '00:00'): self
    {
        return $this->weekly(1, $time);
    }

    /**
     * Schedule job to run at a given time every Tuesday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function tuesday(string $time = '00:00'): self
    {
        return $this->weekly(2, $time);
    }

    /**
     * Schedule job to run at a given time every Wednesday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function wednesday(string $time = '00:00'): self
    {
        return $this->weekly(3, $time);
    }

    /**
     * Schedule job to run at a given time every Thursday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function thursday(string $time = '00:00'): self
    {
        return $this->weekly(4, $time);
    }

    /**
     * Schedule job to run at a given time every Friday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function friday(string $time = '00:00'): self
    {
        return $this->weekly(5, $time);
    }

    /**
     * Schedule job to run at a given time every Saturday.
     *
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function saturday(string $time = '00:00'): self
    {
        return $this->weekly(6, $time);
    }

    /**
     * Schedule job to run on a given day and time each January.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function january(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(1, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each February.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function february(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(2, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each March.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function march(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(3, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each April.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function april(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(4, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each May.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function may(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(5, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each June.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function june(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(6, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each July.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function july(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(7, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each August.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function august(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(8, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each September.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function september(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(9, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each October.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function october(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(10, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each November.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function november(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(11, $day, $time);
    }

    /**
     * Schedule job to run on a given day and time each December.
     *
     * @param int $day
     * @param string $time (Time in 24-hour "HH:MM" format)
     *
     * @return self
     *
     * @throws SyntaxException
     */

    public function december(int $day = 1, string $time = '00:00'): self
    {
        return $this->annually(12, $day, $time);
    }

}