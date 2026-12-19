<?php

use App\Models\Complaint;
use App\Models\Delegation;
use App\Services\ComplaintService;

/*
 | T-417 — reading a confidential report and acting on one are two keys
 | (T-257: «يجب أن يفرض الخادم فصلًا في الصلاحيات»). The second,
 | `handle_confidential_complaint`, was in the matrix and checked by no
 | policy, so anybody who could read a confidential ticket and handle
 | ordinary ones could change a confidential one.
 */

beforeEach(function () {
    seedCore();

    $this->ticket = app(ComplaintService::class)->file([
        'subject_ar' => 'بلاغ',
        'body_ar' => 'نص البلاغ.',
        'category' => Complaint::CONFIDENTIAL_CATEGORY,
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345678',
        'reporter_role' => 'visitor',
    ]);

    expect($this->ticket->is_confidential)->toBeTrue();

    // Reads confidential reports and handles ordinary ones, and no more.
    // T-499 — the reading key is held by the confidential desk alone
    // (PermissionService::ONLY_HELD_BY); the chairman's deputy uses it only
    // under a delegation (ONLY_BY_DELEGATION), here narrowed to those two.
    $this->chairman = userWithRole('board_director');
    $this->reader = userWithRole('deputy_board_director');
    $this->delegate = function (array $keys) {
        Delegation::create([
            'user_id' => $this->reader->id, 'granted_by' => $this->chairman->id, 'permission_keys' => $keys,
            'reason_ar' => 'سفر رئيس مجلس الأمناء', 'starts_at' => now(), 'expires_at' => now()->addDays(7),
        ]);
        $this->reader->forgetGrants();
    };
    ($this->delegate)(['handle_complaint', 'read_confidential_complaint']);
});

it('lets the reader read a confidential report but not act on it', function () {
    expect($this->reader->can('view', $this->ticket))->toBeTrue()
        ->and($this->reader->can('update', $this->ticket))->toBeFalse()
        ->and($this->reader->can('delete', $this->ticket))->toBeFalse();
});

it('lets the holder of the handling key act on it', function () {
    ($this->delegate)(['handle_confidential_complaint']);

    expect($this->reader->can('update', $this->ticket))->toBeTrue();
});

it('keeps an ordinary ticket in the reader\'s hands as before', function () {
    $ordinary = app(ComplaintService::class)->file([
        'subject_ar' => 'تأخر',
        'body_ar' => 'نص.',
        'category' => 'service',
        'reporter_name_ar' => 'زائر',
        'reporter_phone' => '0912345679',
        'reporter_role' => 'visitor',
    ]);

    expect($this->reader->can('update', $ordinary))->toBeTrue();
});

/*
 | T-499 — and a key granted outside the confidential desk is refused, so the
 | case officer of T-417 can no longer be handed the reading key at all.
 */
it('refuses the confidential keys to any role outside the confidential desk, whatever the matrix says', function () {
    $officer = userWithRole('case_officer');
    grantPermission($officer, 'handle_complaint');
    grantPermission($officer, 'read_confidential_complaint');
    grantPermission($officer, 'handle_confidential_complaint');

    expect($officer->can_('read_confidential_complaint'))->toBeFalse()
        ->and($officer->can('view', $this->ticket))->toBeFalse()
        ->and($officer->can('update', $this->ticket))->toBeFalse();
});

it('lets nobody without the reading key open a confidential report, however reached', function () {
    // A role of its own: grantPermission() grants to the role, and the
    // case officer's role was given the reading key above.
    $handler = userWithRole('data_supervisor');
    grantPermission($handler, 'handle_complaint');

    expect($handler->can('view', $this->ticket))->toBeFalse();
});
