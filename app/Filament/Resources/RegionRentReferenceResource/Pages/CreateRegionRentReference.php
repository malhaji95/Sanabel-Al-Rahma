<?php

namespace App\Filament\Resources\RegionRentReferenceResource\Pages;

use App\Filament\Resources\RegionRentReferenceResource;
use App\Models\RegionRentReference;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRegionRentReference extends CreateRecord
{
    protected static string $resource = RegionRentReferenceResource::class;

    /**
     * T-404 — صفٌّ لكلِّ قريةٍ اختيرت, بضغطةٍ واحدة.
     *
     * والكتابةُ نفسُها في النموذج, لا هنا: الصفحةُ تقرأُ ما اختيرَ وتُسلّمُه,
     * فما يُحرَسُ باختبارٍ هو القاعدةُ لا الشاشة.
     */
    protected function handleRecordCreation(array $data): Model
    {
        $written = RegionRentReference::writeForRegions($this->data['region_ids'] ?? [], $data);

        // الصفُّ الأوّلُ هو ما تفتحُه الشاشةُ بعدَ الحفظ, والبقيةُ في القائمة.
        return $written->first() ?? RegionRentReference::create($data);
    }
}
