<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * T-384 — محاولةُ دفعٍ واحدةٌ عبرَ شام كاش.
 *
 * مُدقَّقةٌ بالمادة ٤: الفاتورةُ دفعة, وكلُّ تحوُّلٍ في حالتِها يُكتَبُ مع من
 * أحدثَه — والإشعارُ الآتي من شام كاش ليس له فاعلٌ بشريّ, فيُكتَبُ باسمِ
 * النظامِ كما يُكتَبُ كلُّ ما لم يجلسْ خلفَه أحد.
 *
 * ولا حذفَ ناعماً هنا: المادةُ ٣ تذكرُ المستفيدَ والملفَّ والتبرع, والفاتورةُ
 * ليست منها. صفُّها سجلُّ محاولةٍ لا سجلُّ مال؛ والمالُ في «donations».
 */
class PaymentBill extends Model
{
    use Auditable;

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const EXPIRED = 'expired';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'integer',
        'tran_id' => 'integer',
        'settled_at' => 'datetime',
    ];

    public function donation(): BelongsTo
    {
        return $this->belongsTo(Donation::class);
    }

    /**
     * T-391 — فاتورةٌ بلا تبرعٍ خلفَها.
     *
     * فراغُ «donation_id» معناه واحدٌ لا ثاني له: فاتورةُ تحقُّقٍ من الطريق,
     * فُتِحتْ لتُثبِتَ أنّ الدفعَ والإشعارَ يعملان. لا مالَ لها في النظامِ
     * ولا متبرعَ, فلا تُحرّكُ رقماً ولا تظهرُ لأحد.
     */
    public function isProbe(): bool
    {
        return $this->donation_id === null;
    }

    /** هل انتهى أمرُها؟ فاتورةٌ استقرّتْ لا يُعادُ النظرُ فيها. */
    public function settled(): bool
    {
        return $this->status !== self::PENDING;
    }
}
