<?php

/*
 | T-347 — the family file as data, so the field application can draw it
 | offline and the server can read back what was filled in.
 |
 | «إذا الحقول كلها بكون ممتاز» — the whole file, not a short version of it:
 | ten steps, 186 fields, eight repeating lists.
 |
 | Generated once from `BeneficiaryResource` and from the database itself,
 | and kept honest by a test rather than by machinery. Serialising Filament's
 | own form on every request was tried first: the schema can only be read
 | inside a Livewire context, and building one there each time is fragile and
 | expensive. So the shape lives here, as data, and
 | `TheFieldFormMatchesTheFileTest` fails the moment it and the database
 | disagree — a column added to a step, a field whose column was renamed, a
 | mandatory column nobody put on a screen.
 |
 | `required` is read from the database, not from the form: a field the
 | database refuses to store without is required wherever it is typed.
 */
return [

    'beneficiary.step_identity' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'legacy_file_no', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.legacy_file_no'],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => true, 'label' => 'sanabel.beneficiary.national_id'],
            ['name' => 'first_name', 'type' => 'text', 'required' => true, 'label' => 'sanabel.beneficiary.first_name'],
            ['name' => 'father_name', 'type' => 'text', 'required' => true, 'label' => 'sanabel.beneficiary.father_name'],
            ['name' => 'family_name', 'type' => 'text', 'required' => true, 'label' => 'sanabel.beneficiary.family_name'],
            ['name' => 'gender', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.gender'],
            ['name' => 'birth_date', 'type' => 'date', 'required' => false, 'label' => 'sanabel.beneficiary.birth_date'],
            ['name' => 'has_documented_condition', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.has_documented_condition'],
            ['name' => 'unable_to_earn', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.unable_to_earn'],
            // T-482 — «معال»: one of the family the support is for, ON
            // unless the delegate switches it off. `dependent` is the rules'.
            ['name' => 'counted_in_need', 'type' => 'bool', 'required' => false, 'default' => true, 'label' => 'sanabel.beneficiary.counted_in_need'],
            // T-484 — «صفة صاحب الطلب»: in need, or the caretaker of minors.
            ['name' => 'applicant_capacity', 'type' => 'select', 'required' => false, 'default' => 'in_need', 'label' => 'sanabel.beneficiary.applicant_capacity'],
            ['name' => 'phone_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.phone'],
            ['name' => 'wallet_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.wallet'],
            ['name' => 'association_id', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.association'],
            ['name' => 'region_id', 'type' => 'select', 'required' => true, 'label' => 'sanabel.beneficiary.region'],
            ['name' => 'town_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.town_ar'],
            ['name' => 'quarter_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.quarter_ar'],
            ['name' => 'latitude', 'type' => 'hidden', 'required' => false, 'label' => 'sanabel.beneficiary.latitude'],
            ['name' => 'longitude', 'type' => 'hidden', 'required' => false, 'label' => 'sanabel.beneficiary.longitude'],
            ['name' => 'marital_status', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.marital_status'],
            ['name' => 'spouse_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.spouse_name_ar'],
            ['name' => 'spouse_national_id_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.spouse_national_id'],
            ['name' => 'spouse_work_status', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.spouse_work_status'],
            ['name' => 'spouse_profession_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.profession_ar'],
            ['name' => 'spouse_workplace_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.workplace_ar'],
            ['name' => 'spouse_work_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.work_income'],
            // T-496 — «معال» on the spouse of a married applicant: priced in
            // the need, ON unless the delegate switches it off. Its own label:
            // the applicant's «معال» box is on the same step.
            ['name' => 'spouse_counted_in_need', 'type' => 'bool', 'required' => false, 'default' => true, 'label' => 'sanabel.beneficiary.spouse_counted_in_need_box'],
            ['name' => 'work_status', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.work_status'],
            ['name' => 'profession_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.profession_ar'],
            ['name' => 'workplace_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.workplace_ar'],
            ['name' => 'work_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.work_income'],
            ['name' => 'sought_trade_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.sought_trade_ar'],
            ['name' => 'has_certificate', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.has_certificate'],
            ['name' => 'certificate_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.certificate_ar'],
            ['name' => 'experience_years', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.experience_years'],
            ['name' => 'can_teach_quran', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.can_teach_quran'],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.smokes'],
            ['name' => 'has_quran_memorizers', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.has_quran_memorizers'],
            ['name' => 'quran_memorizer_count', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.quran_memorizer_count'],
            ['name' => 'support_type', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.support_type'],
            ['name' => 'zakat_recommended', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.zakat.recommended'],
            ['name' => 'zakat_category', 'type' => 'select', 'required' => false, 'label' => 'sanabel.zakat.category'],
            ['name' => 'case_classifications', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.case_classification'],
            ['name' => 'is_shareable', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.is_shareable'],
            ['name' => 'previous_aid_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.beneficiary.previous_aid'],
            ['name' => 'management_note_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.classify.note'],
        ]],
    ],

    'beneficiary.step_members' => [
        ['table' => 'household_members', 'repeats' => true, 'relation' => 'members', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => true, 'label' => 'sanabel.household_member.name'],
            ['name' => 'family_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.family_name'],
            ['name' => 'father_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.father_name'],
            ['name' => 'mother_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.mother_name'],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.national_id'],
            ['name' => 'relation', 'type' => 'select', 'required' => true, 'label' => 'sanabel.household_member.relation'],
            ['name' => 'relation_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.relation_other_ar'],
            ['name' => 'birth_date', 'type' => 'date', 'required' => false, 'label' => 'sanabel.beneficiary.birth_date'],
            ['name' => 'birth_year', 'type' => 'text', 'required' => true, 'label' => 'sanabel.household_member.birth_year'],
            ['name' => 'gender', 'type' => 'select', 'required' => true, 'label' => 'sanabel.beneficiary.gender'],
            ['name' => 'person_class', 'type' => 'select', 'required' => true, 'label' => 'sanabel.household_member.person_class'],
            ['name' => 'marital_status', 'type' => 'select', 'required' => false, 'label' => 'sanabel.beneficiary.marital_status'],
            ['name' => 'spouse_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.spouse_name_ar'],
            ['name' => 'spouse_national_id_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.spouse_national_id'],
            ['name' => 'is_orphan', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.household_member.is_orphan'],
            ['name' => 'occupation', 'type' => 'select', 'required' => false, 'label' => 'sanabel.household_member.occupation'],
            ['name' => 'occupation_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.occupation_other_ar'],
            ['name' => 'school_stage', 'type' => 'select', 'required' => false, 'label' => 'sanabel.household_member.school_stage'],
            ['name' => 'school_grade_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.school_grade_ar'],
            ['name' => 'workplace_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.workplace_ar'],
            ['name' => 'work_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.work_income'],
            ['name' => 'sought_trade_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.sought_trade_ar'],
            ['name' => 'has_certificate', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.has_certificate'],
            ['name' => 'certificate_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.certificate_ar'],
            ['name' => 'experience_years', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.experience_years'],
            ['name' => 'can_teach_quran', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.can_teach_quran'],
            ['name' => 'pension_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.pension_income'],
            ['name' => 'condition_description_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.household_member.condition_description_ar'],
            ['name' => 'doctor_phone_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.doctor_phone'],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.smokes'],
            ['name' => 'is_quran_memorizer', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.household_member.is_quran_memorizer'],
            ['name' => 'skills_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.skills_ar'],
            ['name' => 'has_chronic_illness', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.household_member.has_chronic_illness'],
            ['name' => 'chronic_illness_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.chronic_illness_ar'],
            ['name' => 'has_documented_condition', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.has_documented_condition'],
            // T-482 — «معال»: one of the family the support is for, ON
            // unless the delegate switches it off. `dependent` is the rules'.
            ['name' => 'counted_in_need', 'type' => 'bool', 'required' => false, 'default' => true, 'label' => 'sanabel.beneficiary.counted_in_need'],
            ['name' => 'unable_to_earn', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.unable_to_earn'],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.household_member.notes'],
        ]],
    ],

    'beneficiary.step_income' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'livelihood_means', 'type' => 'many', 'required' => false, 'label' => 'sanabel.livelihood.question'],
            ['name' => 'livelihood_means_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.livelihood.other_ar'],
        ]],
        ['table' => 'incomes', 'repeats' => true, 'relation' => 'incomes', 'fields' => [
            ['name' => 'source_type', 'type' => 'text', 'required' => true, 'label' => 'sanabel.income.source'],
            ['name' => 'amount', 'type' => 'text', 'required' => true, 'label' => 'sanabel.income.amount'],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.income.is_stable_q'],
            ['name' => 'recurrence', 'type' => 'select', 'required' => false, 'label' => 'sanabel.income.recurrence'],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false, 'label' => 'sanabel.income.times_per_year'],
        ]],
    ],

    'beneficiary.step_housing' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'furnishing_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.housing.furnishing_ar'],
            ['name' => 'situation_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.beneficiary.situation_ar'],
            ['name' => 'story_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.beneficiary.story_ar'],
        ]],
        ['table' => 'housing', 'repeats' => false, 'fields' => [
            ['name' => 'housing_type', 'type' => 'select', 'required' => true, 'label' => 'sanabel.housing.type'],
            ['name' => 'type_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.type_other_ar'],
            ['name' => 'monthly_rent', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.rent'],
            ['name' => 'rent_period', 'type' => 'select', 'required' => false, 'label' => 'sanabel.housing.rent_period'],
            ['name' => 'habitable_rooms', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.habitable_rooms'],
            ['name' => 'bathrooms', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.bathrooms'],
            ['name' => 'has_kitchen', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.housing.has_kitchen'],
            ['name' => 'safety_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.housing.safety'],
            ['name' => 'services_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.housing.services'],
            ['name' => 'eviction_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.housing.eviction'],
            ['name' => 'home_impression', 'type' => 'select', 'required' => false, 'label' => 'sanabel.housing.home_impression'],
            ['name' => 'missing_items', 'type' => 'many', 'required' => false, 'label' => 'sanabel.housing.missing_items'],
            ['name' => 'missing_items_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.missing_items_other_ar'],
            ['name' => 'landlord_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.landlord_name'],
            ['name' => 'landlord_phone_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.housing.landlord_phone'],
        ]],
    ],

    'beneficiary.step_health' => [
        ['table' => 'health_records', 'repeats' => true, 'relation' => 'healthRecords', 'fields' => [
            ['name' => 'condition', 'type' => 'select', 'required' => false, 'label' => 'sanabel.health.condition'],
            ['name' => 'severity_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.health.severity'],
            ['name' => 'economic_impact_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.health.economic_impact'],
            ['name' => 'care_burden_band', 'type' => 'select', 'required' => false, 'label' => 'sanabel.health.care_burden'],
            ['name' => 'monthly_medical_cost', 'type' => 'text', 'required' => false, 'label' => 'sanabel.health.monthly_cost'],
            ['name' => 'ongoing_treatment', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.health.ongoing_treatment'],
            ['name' => 'treatment_place_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.health.treatment_place_ar'],
            ['name' => 'doctor_name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.health.doctor_name_ar'],
            ['name' => 'doctor_phone_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.doctor_phone'],
            ['name' => 'medicines_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.health.medicines_ar'],
            ['name' => 'medicine_kinds', 'type' => 'many', 'required' => false, 'label' => 'sanabel.health.medicine_kinds'],
            ['name' => 'medicine_kinds_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.health.medicine_kinds_other_ar'],
            ['name' => 'description_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.health.description'],
        ]],
    ],

    'beneficiary.step_assets' => [
        ['table' => 'assets', 'repeats' => true, 'relation' => 'assets', 'fields' => [
            ['name' => 'kind', 'type' => 'select', 'required' => true, 'label' => 'sanabel.asset.kind'],
            ['name' => 'kind_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.asset.kind_other_ar'],
            ['name' => 'belongs_to', 'type' => 'select', 'required' => false, 'label' => 'sanabel.asset.belongs_to'],
            ['name' => 'necessity', 'type' => 'select', 'required' => false, 'label' => 'sanabel.asset.necessity'],
            ['name' => 'necessity_reason_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.asset.necessity_reason_ar'],
            ['name' => 'estimated_value', 'type' => 'text', 'required' => false, 'label' => 'sanabel.asset.estimated_value'],
            ['name' => 'net_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.asset.net_income'],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.income.is_stable_q'],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false, 'label' => 'sanabel.income.times_per_year'],
            ['name' => 'is_exploited', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.asset.is_exploited'],
            ['name' => 'has_control', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.asset.has_control'],
            ['name' => 'details_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.asset.details_ar'],
        ]],
        ['table' => 'livestock', 'repeats' => true, 'relation' => 'livestock', 'fields' => [
            ['name' => 'kind', 'type' => 'select', 'required' => true, 'label' => 'sanabel.asset.kind'],
            ['name' => 'kind_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.asset.kind_other_ar'],
            ['name' => 'head_count', 'type' => 'text', 'required' => false, 'label' => 'sanabel.livestock.head_count'],
            ['name' => 'income_kind', 'type' => 'select', 'required' => false, 'label' => 'sanabel.livestock.income_kind'],
            ['name' => 'monthly_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.livestock.monthly_income'],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.income.is_stable_q'],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false, 'label' => 'sanabel.income.times_per_year'],
        ]],
    ],

    'beneficiary.step_obligations' => [
        ['table' => 'caregivers', 'repeats' => true, 'relation' => 'caregivers', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.name'],
            ['name' => 'relation', 'type' => 'select', 'required' => false, 'label' => 'sanabel.household_member.relation'],
            ['name' => 'relation_other_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.household_member.relation_other_ar'],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.national_id'],
            ['name' => 'income_source_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.caregiver.income_source_ar'],
            ['name' => 'monthly_support', 'type' => 'text', 'required' => false, 'label' => 'sanabel.caregiver.monthly_support'],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.smokes'],
            ['name' => 'neighbours_help', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.caregiver.neighbours_help'],
            ['name' => 'neighbours_support', 'type' => 'text', 'required' => false, 'label' => 'sanabel.caregiver.neighbours_support'],
            ['name' => 'neighbours_relation', 'type' => 'text', 'required' => false, 'label' => 'sanabel.caregiver.neighbours_relation'],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.household_member.notes'],
        ]],
        ['table' => 'debts', 'repeats' => true, 'relation' => 'debts', 'fields' => [
            ['name' => 'creditor_name_ar', 'type' => 'text', 'required' => true, 'label' => 'sanabel.debt.creditor_name_ar'],
            ['name' => 'amount', 'type' => 'text', 'required' => true, 'label' => 'sanabel.income.amount'],
            ['name' => 'creditor_address_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.debt.creditor_address_ar'],
            ['name' => 'creditor_phone_encrypted', 'type' => 'text', 'required' => false, 'label' => 'sanabel.debt.creditor_phone'],
            ['name' => 'months', 'type' => 'text', 'required' => false, 'label' => 'sanabel.debt.months'],
            ['name' => 'has_due_date', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.debt.has_due_date'],
            ['name' => 'due_date', 'type' => 'date', 'required' => false, 'label' => 'sanabel.debt.due_date'],
            ['name' => 'nature_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.debt.nature_ar'],
            ['name' => 'reason_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.debt.reason_ar'],
            ['name' => 'is_essential', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.debt.is_essential'],
            ['name' => 'verification_method', 'type' => 'select', 'required' => false, 'label' => 'sanabel.debt.verification_method'],
            ['name' => 'verification_note_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.debt.verification_note_ar'],
        ]],
        ['table' => 'support_sources', 'repeats' => true, 'relation' => 'supportSources', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => true, 'label' => 'sanabel.household_member.name'],
            ['name' => 'kind', 'type' => 'select', 'required' => false, 'label' => 'sanabel.asset.kind'],
            ['name' => 'amount', 'type' => 'text', 'required' => false, 'label' => 'sanabel.income.amount'],
            ['name' => 'is_confirmed', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.support_source.is_confirmed'],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false, 'label' => 'sanabel.income.times_per_year'],
            ['name' => 'purpose', 'type' => 'select', 'required' => false, 'label' => 'sanabel.support_source.purpose'],
            ['name' => 'purpose_note_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.support_source.purpose_note_ar'],
            ['name' => 'need_addition_id', 'type' => 'select', 'required' => false, 'label' => 'sanabel.support_source.need_addition'],
            ['name' => 'coverage_month', 'type' => 'date', 'required' => false, 'label' => 'sanabel.support_source.coverage_month'],
            ['name' => 'paid_on', 'type' => 'date', 'required' => false, 'label' => 'sanabel.support_source.paid_on'],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.household_member.notes'],
        ]],
    ],

    'beneficiary.step_proposal' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'livelihood_proposal_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.beneficiary.livelihood_proposal_ar'],
            ['name' => 'proposal_skills_ar', 'type' => 'text_long', 'required' => false, 'label' => 'sanabel.beneficiary.proposal_skills_ar'],
            ['name' => 'proposal_cost', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.proposal_cost'],
            ['name' => 'surveyed_by_ar', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.surveyed_by_ar'],
        ]],
    ],

    'beneficiary.step_consents' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'donor_visit_consent', 'type' => 'bool', 'required' => false, 'label' => 'sanabel.beneficiary.donor_visit_consent'],
            ['name' => 'donor_visit_consent_on', 'type' => 'date', 'required' => false, 'label' => 'sanabel.beneficiary.donor_visit_consent_on'],
            ['name' => 'privacy_policy_seen', 'type' => 'bool', 'required' => true, 'label' => 'sanabel.beneficiary.privacy_policy_seen'],
            ['name' => 'privacy_consent', 'type' => 'bool', 'required' => true, 'label' => 'sanabel.beneficiary.privacy_consent'],
            ['name' => 'privacy_consent_on', 'type' => 'date', 'required' => false, 'label' => 'sanabel.beneficiary.privacy_consent_on'],
            ['name' => 'privacy_policy_version', 'type' => 'text', 'required' => false, 'label' => 'sanabel.privacy.version_in_force'],
            ['name' => 'declaration_on', 'type' => 'date', 'required' => false, 'label' => 'sanabel.beneficiary.declaration_on'],
        ]],
    ],

    'beneficiary.step_urgency' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'declared_monthly_income', 'type' => 'text', 'required' => false, 'label' => 'sanabel.beneficiary.declared_monthly_income'],
        ]],
    ],

];
