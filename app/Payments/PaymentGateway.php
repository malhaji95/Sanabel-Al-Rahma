<?php

namespace App\Payments;

use App\Models\Donation;

/**
 * Rule 7 — the one interface allowed to exist with a single implementation,
 * and it still has one. In phase 1 a human moved the money and the system
 * recorded it. In phase 2 شام كاش moves it, and what changed is the proof,
 * not the path: the donation is recorded here exactly as before, pending,
 * and an answer signed by the bank stands where an accountant reading a
 * photographed slip used to stand. A second driver would buy nothing.
 */
interface PaymentGateway
{
    /** Records an intent to pay. Never moves money. */
    public function record(array $payload): Donation;

    /**
     * Marks money as actually received, after the proof has been checked.
     *
     * T-384 — the verifier may be nobody. A transfer confirmed by the bank
     * itself has no accountant behind it, and naming one would be a lie in
     * the audit trail. Null is that case and only that case.
     */
    public function verify(Donation $donation, ?int $verifierId): Donation;

    public function reject(Donation $donation, ?int $verifierId, string $reason): Donation;

    public function key(): string;
}
