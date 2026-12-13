<?php

use App\Models\Complaint;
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
    $this->reader = userWithRole('case_officer');
    grantPermission($this->reader, 'handle_complaint');
    grantPermission($this->reader, 'read_confidential_complaint');
});

it('lets the reader read a confidential report but not act on it', function () {
    expect($this->reader->can('view', $this->ticket))->toBeTrue()
        ->and($this->reader->can('update', $this->ticket))->toBeFalse()
        ->and($this->reader->can('delete', $this->ticket))->toBeFalse();
});

it('lets the holder of the handling key act on it', function () {
    grantPermission($this->reader, 'handle_confidential_complaint');

    expect($this->reader->fresh()->can('update', $this->ticket))->toBeTrue();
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

it('lets nobody without the reading key open a confidential report, however reached', function () {
    // A role of its own: grantPermission() grants to the role, and the
    // case officer's role was given the reading key above.
    $handler = userWithRole('data_supervisor');
    grantPermission($handler, 'handle_complaint');

    expect($handler->can('view', $this->ticket))->toBeFalse();
});
