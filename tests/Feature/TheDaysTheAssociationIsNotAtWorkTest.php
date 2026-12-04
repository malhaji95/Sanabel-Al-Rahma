<?php

use App\Models\OfficialHoliday;
use App\Models\Setting;
use App\Services\OverdueTaskAlerts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 | T-358 — ت-٤: تقويم العطل الرسمية.
 |
 | T-240 gave the association a working week — «نعتمد مدة يومين عمل» — and the
 | arithmetic that counts those two days already skips Friday and Saturday. It
 | did not skip Eid.
 |
 | So a request landing on the eve of a four-day holiday fell due in the
 | middle of it, the desk was marked late for days nobody was at work, and the
 | alert that fired taught people to ignore alerts. That is the whole of what
 | is fixed here, and the rows below are mostly about not breaking the
 | arithmetic that already worked.
 */

beforeEach(function () {
    seedCore();
    OfficialHoliday::forget();

    // The association's own week, named rather than assumed.
    Setting::put('weekend_days', ['friday', 'saturday']);
    Setting::forgetLoaded();

    $this->alerts = app(OverdueTaskAlerts::class);
});

function holiday(string $date, string $name = 'عيد'): OfficialHoliday
{
    return OfficialHoliday::create(['holiday_on' => $date, 'name_ar' => $name]);
}

it('counts plain working days when the calendar is empty', function () {
    // Monday 7 December 2026 + two working days = Wednesday.
    $due = $this->alerts->dueAt(Carbon::parse('2026-12-07 09:00'), 2);

    expect($due->toDateString())->toBe('2026-12-09');
});

it('still steps over the association weekend', function () {
    // Thursday + two working days: Friday and Saturday are not work, so it
    // lands on Monday.
    $due = $this->alerts->dueAt(Carbon::parse('2026-12-10 14:00'), 2);

    expect($due->toDateString())->toBe('2026-12-14');
});

it('steps over a holiday the way it steps over a weekend', function () {
    holiday('2026-12-08', 'عيد');

    // Monday + two working days, with Tuesday a holiday: Wednesday and
    // Thursday are the two days, so it falls due on Thursday.
    $due = $this->alerts->dueAt(Carbon::parse('2026-12-07 09:00'), 2);

    expect($due->toDateString())->toBe('2026-12-10');
});

it('steps over a holiday that runs several days', function () {
    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $day) {
        holiday($day, 'عيد الفطر');
    }

    /*
     | Monday, then three days of Eid, then the association's own weekend.
     | The first two days anybody is at work are Sunday the 13th and Monday
     | the 14th, so that is when it falls due.
     */
    $due = $this->alerts->dueAt(Carbon::parse('2026-12-07 09:00'), 2);

    expect($due->toDateString())->toBe('2026-12-14');
});

it('changes nothing when a holiday falls on a weekend', function () {
    $before = $this->alerts->dueAt(Carbon::parse('2026-12-10 14:00'), 2);

    holiday('2026-12-11', 'عطلة تصادف الجمعة');
    OfficialHoliday::forget();

    $after = $this->alerts->dueAt(Carbon::parse('2026-12-10 14:00'), 2);

    // A day counted as not-work twice is still one day.
    expect($after->toDateString())->toBe($before->toDateString());
});

it('falls back to plain days rather than counting for ever', function () {
    // A year of holidays is not a calendar anybody meant to enter, and the
    // arithmetic must not walk off the end of it looking for a working day.
    $start = Carbon::parse('2026-12-07');

    for ($i = 0; $i < 400; $i++) {
        OfficialHoliday::create([
            'holiday_on' => $start->copy()->addDays($i)->toDateString(),
            'name_ar' => 'عطلة',
        ]);
    }

    OfficialHoliday::forget();

    $due = $this->alerts->dueAt($start->copy(), 2);

    expect($due->toDateString())->toBe('2026-12-09');
});

it('keeps the weekend fallback it already had', function () {
    Setting::put('weekend_days', [
        'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday',
    ]);
    Setting::forgetLoaded();

    $due = $this->alerts->dueAt(Carbon::parse('2026-12-07'), 2);

    expect($due->toDateString())->toBe('2026-12-09');
});

it('refuses the same day twice', function () {
    holiday('2026-12-08');

    // One row a day, said by the database rather than by whoever is typing.
    expect(fn () => holiday('2026-12-08', 'نفس اليوم باسم آخر'))
        ->toThrow(QueryException::class);
});

it('answers from one read rather than one a day', function () {
    holiday('2026-12-08');
    OfficialHoliday::forget();

    // `dueAt` walks a day at a time and a desk's list calls it per row. A
    // query per day would turn one screen into hundreds.
    DB::enableQueryLog();
    DB::flushQueryLog();

    foreach (range(1, 20) as $ignored) {
        $this->alerts->dueAt(Carbon::parse('2026-12-07'), 5);
    }

    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
});

it('forgets what it read when the calendar changes', function () {
    $due = $this->alerts->dueAt(Carbon::parse('2026-12-07'), 2);
    expect($due->toDateString())->toBe('2026-12-09');

    holiday('2026-12-08');

    // Written through the model, so the memo is dropped without anybody
    // remembering to drop it.
    expect($this->alerts->dueAt(Carbon::parse('2026-12-07'), 2)->toDateString())
        ->toBe('2026-12-10');
});
