<?php
// output-filter: library (it prints only inside api/drip/sender.php and event_processor.php, which require it
// after their secret-filter block has installed the filter)
/**
 * One run at a time for od9's drip jobs, api/drip/sender.php and api/drip/event_processor.php (TIER2 L207,
 * 2026-11-30).
 *
 * Why. sender.php selects every due enrollment, sends, then logs and advances; nothing claims a row first, so two
 * runs that overlap send the same step to the same person twice. event_processor.php keeps one enrollment per
 * (member, sequence) with a SELECT-then-INSERT and no unique index, so two runs can enrol one event twice. From
 * 2026-09-01 to 2026-11-30 both scripts ran every five minutes, at the same minute, from TWO crontabs: the bot
 * box's (ultimaterage, through sudo -u offda9) and offda9's own. od9_drip_log held no rows when that was found,
 * so nobody had been mailed twice. One schedule is left, the bot box's, whose heartbeats the bot's
 * pipeline_monitor watches (tools/crontab.offda9.txt says why); this lock also covers a run that outlasts its
 * five minutes, which a single schedule does not prevent.
 *
 * How. flock(LOCK_EX | LOCK_NB) on od9-drip-<job>.lock in the account's ~/tmp (/home/offda9/tmp): outside the
 * docroot, where a stray file reads to the prod sentinel as an untracked live file, and not /tmp, which a cron
 * job inside CageFS and one started by sudo from another account need not share. Both scripts call it before
 * they load the database. A run that finds the lock held prints one line and exits 0. A run that finds it held
 * for longer than OD9_DRIP_STUCK_SECONDS exits 1, so a hung run is not hidden behind skipped ones: the bot's
 * cron line then writes FAIL to the job's heartbeat and pipeline_monitor says so. The kernel drops the lock
 * when its holder exits, so a crashed run never leaves one behind.
 *
 * php.net/manual/en/function.flock.php (read 2026-11-30): the lock lasts until fclose() or until the handle is
 * garbage collected, so the handle stays in a static for the life of the process; on Windows flock() is
 * mandatory locking, on Linux advisory (every party here takes it the same way).
 *
 * Proved by tests/test_drip_run_lock.php, which runs both scripts laid out as on the server.
 */

const OD9_DRIP_STUCK_SECONDS = 1800;

function od9_drip_run_lock(string $job): void
{
    static $held = [];
    if (isset($held[$job])) {
        return;
    }
    $dir = dirname(__DIR__, 2) . '/tmp';
    if (!is_dir($dir)) {
        fwrite(STDERR, "[drip lock: $job] the lock folder $dir is missing; locking in " . sys_get_temp_dir() . " instead\n");
        $dir = sys_get_temp_dir();
    }
    $path = rtrim($dir, '/\\') . '/od9-drip-' . $job . '.lock';
    $fh = fopen($path, 'c');
    if ($fh === false) {
        fwrite(STDERR, "[drip lock: $job] cannot open the run lock $path (" . (error_get_last()['message'] ?? 'no reason given')
            . "); not running\n");
        exit(1);
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        // The holder's age, from this run's own handle on the same file: its mtime is the holder's stamp below.
        // A failed fstat reads as age 0 (held, not stuck), never as decades.
        $age = time() - (int) (fstat($fh)['mtime'] ?? time());
        if ($age > OD9_DRIP_STUCK_SECONDS) {
            echo "[drip lock: $job] another run has held the lock for " . intdiv($age, 60) . " min, longer than "
                . intdiv(OD9_DRIP_STUCK_SECONDS, 60) . " min: it looks stuck ($path)\n";
            exit(1);
        }
        echo "[drip lock: $job] another run holds the lock; this one exits without doing anything\n";
        exit(0);
    }
    // Stamp the time this run took the lock, through its own handle: the write moves the file's mtime, which a run
    // that finds the lock held reads as this one's age; the line names the holder for whoever reads the file.
    if (!ftruncate($fh, 0) || fwrite($fh, getmypid() . ' ' . gmdate('Y-m-d\TH:i:s\Z') . "\n") === false || !fflush($fh)) {
        fwrite(STDERR, "[drip lock: $job] could not stamp the run lock $path (" . (error_get_last()['message'] ?? 'no reason given')
            . "); a run that finds it held may misread its age\n");
    }
    $held[$job] = $fh;
}
