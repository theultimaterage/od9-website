<?php
// output-filter: library (it prints one line, from the jobs that call it after their secret-filter block)
/**
 * The founder's hold on od9's own marketing mail (2026-11-30).
 *
 * Why: the welcome series' first mail went out to 6 signups on 2026-11-30, and he answered: "why don't you hold off
 * on sending emails? I said that we have to fix the e-mails because of the manifesto's faults; fixing the email drip
 * is not something I plan to fix today considering the fact that we have to completely revamp the manifesto itself."
 * That rewrite takes months. The weekly LoveLogic mail rests on the manifesto (its weeks resolve chapter macros from
 * data/manifesto-map.json), and the drip is to be fixed as part of the same rewrite.
 *
 * What: while OD9_EMAIL_HOLD is true, od9_email_hold() ends the calling job with exit 0 and one line, before it
 * loads the database:
 *   api/drip/sender.php                   sends nothing (the 6 welcome enrolments wait at step 1)
 *   api/drip/event_processor.php          enrols nobody and leaves the webhook rows unprocessed
 *   api/drip/weekly_lovelogic_sender.php  sends nothing; --dry-run, which sends nothing, still runs
 * Exit 0 keeps the bot's heartbeats for these jobs OK: a hold is not a failure. Transactional mail (a signup's
 * confirmation, the contact form) is not held, because holding it would break signups.
 *
 * Lifting it is his word, not a session's: set OD9_EMAIL_HOLD to false and change the pin in
 * tests/test_email_hold.php in the same commit, quoting him. Decide the backlog first: the processor then enrols
 * every confirmed signup without a welcome and works through the webhook rows that waited (200 a run), and the 6
 * welcome enrolments resume at step 1 (day 1), however long after their day 0.
 *
 * Proved by tests/test_email_hold.php.
 */

const OD9_EMAIL_HOLD = true;
const OD9_EMAIL_HOLD_SINCE = '2026-11-30';

/** Ends the calling job with exit 0 and one line while the hold is on; returns when it is off. */
function od9_email_hold(string $job): void
{
    if (!OD9_EMAIL_HOLD) {
        return;
    }
    echo "[$job] held: the founder's hold on od9's marketing mail since " . OD9_EMAIL_HOLD_SINCE
        . " (includes/email_hold.php); this run did nothing\n";
    exit(0);
}
