<?php

use App\Models\AuditLog;
use App\Models\OfficialHoliday;

/*
 | T-362 — one act, one id, and a queue worker is not one act.
 |
 | T-360 gives every audit row the id of the request that wrote it, so that
 | two hundred reads from one address in one hour can be counted as acts
 | rather than as rows. The id lives in a static, which is right for a web
 | request: the process ends and the id dies with it.
 |
 | A worker does not end. `queue:work` runs for hours, and every row written
 | by every job it picked up carried one id — a day of unrelated work reading
 | as a single act. An id that is wrong is worse than no id, because somebody
 | believes it.
 */

it('starts a new act for every job a worker picks up', function () {
    $first = AuditLog::requestId();

    // What `Queue::before` does, which is what the worker does between jobs.
    AuditLog::forgetRequestId();

    expect(AuditLog::requestId())->not->toBe($first);
});

it('keeps one id for the length of one act', function () {
    $id = AuditLog::requestId();

    expect(AuditLog::requestId())->toBe($id)
        ->and(AuditLog::requestId())->toBe($id);
});

it('forgets the holiday calendar between jobs', function () {
    seedCore();

    expect(OfficialHoliday::dates())->toHaveCount(0);

    OfficialHoliday::withoutEvents(fn () => OfficialHoliday::create([
        'holiday_on' => '2026-12-25', 'name_ar' => 'عطلة',
    ]));

    // Written by somebody else's process, so this one's memo never heard.
    expect(OfficialHoliday::dates())->toHaveCount(0);

    OfficialHoliday::forget();

    expect(OfficialHoliday::dates())->toHaveCount(1);
});

it('hooks the worker itself, not only the methods', function () {
    // The rule is only true if something calls them between jobs. This holds
    // that the application asked the queue to.
    $source = file_get_contents(app_path('Providers/AppServiceProvider.php'));

    expect($source)->toContain('Queue::before(')
        ->and($source)->toContain('AuditLog::forgetRequestId()')
        ->and($source)->toContain('OfficialHoliday::forget()')
        ->and($source)->toContain('Setting::forgetLoaded()');
});
