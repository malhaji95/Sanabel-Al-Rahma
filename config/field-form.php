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
            ['name' => 'file_number', 'type' => 'text', 'required' => true],
            ['name' => 'legacy_file_no', 'type' => 'text', 'required' => false],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => true],
            ['name' => 'first_name', 'type' => 'text', 'required' => true],
            ['name' => 'father_name', 'type' => 'text', 'required' => true],
            ['name' => 'family_name', 'type' => 'text', 'required' => true],
            ['name' => 'gender', 'type' => 'select', 'required' => false],
            ['name' => 'birth_date', 'type' => 'date', 'required' => false],
            ['name' => 'has_documented_condition', 'type' => 'bool', 'required' => false],
            ['name' => 'unable_to_earn', 'type' => 'bool', 'required' => false],
            ['name' => 'dependent', 'type' => 'bool', 'required' => false],
            ['name' => 'phone_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'wallet_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'association_id', 'type' => 'select', 'required' => false],
            ['name' => 'region_id', 'type' => 'select', 'required' => true],
            ['name' => 'town_ar', 'type' => 'text', 'required' => false],
            ['name' => 'quarter_ar', 'type' => 'text', 'required' => false],
            ['name' => 'latitude', 'type' => 'hidden', 'required' => false],
            ['name' => 'longitude', 'type' => 'hidden', 'required' => false],
            ['name' => 'marital_status', 'type' => 'select', 'required' => false],
            ['name' => 'spouse_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'spouse_national_id_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'spouse_work_status', 'type' => 'select', 'required' => false],
            ['name' => 'spouse_profession_ar', 'type' => 'text', 'required' => false],
            ['name' => 'spouse_workplace_ar', 'type' => 'text', 'required' => false],
            ['name' => 'spouse_work_income', 'type' => 'text', 'required' => false],
            ['name' => 'work_status', 'type' => 'select', 'required' => false],
            ['name' => 'profession_ar', 'type' => 'text', 'required' => false],
            ['name' => 'workplace_ar', 'type' => 'text', 'required' => false],
            ['name' => 'work_income', 'type' => 'text', 'required' => false],
            ['name' => 'sought_trade_ar', 'type' => 'text', 'required' => false],
            ['name' => 'has_certificate', 'type' => 'bool', 'required' => false],
            ['name' => 'certificate_ar', 'type' => 'text', 'required' => false],
            ['name' => 'experience_years', 'type' => 'text', 'required' => false],
            ['name' => 'can_teach_quran', 'type' => 'bool', 'required' => false],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false],
            ['name' => 'has_quran_memorizers', 'type' => 'bool', 'required' => false],
            ['name' => 'quran_memorizer_count', 'type' => 'text', 'required' => false],
            ['name' => 'support_type', 'type' => 'select', 'required' => false],
            ['name' => 'zakat_recommended', 'type' => 'bool', 'required' => false],
            ['name' => 'zakat_category', 'type' => 'select', 'required' => false],
            ['name' => 'case_classifications', 'type' => 'select', 'required' => false],
            ['name' => 'is_shareable', 'type' => 'bool', 'required' => false],
            ['name' => 'previous_aid_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'management_note_ar', 'type' => 'text_long', 'required' => false],
        ]],
    ],

    'beneficiary.step_members' => [
        ['table' => 'household_members', 'repeats' => true, 'relation' => 'members', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => true],
            ['name' => 'family_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'father_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'mother_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'relation', 'type' => 'select', 'required' => true],
            ['name' => 'relation_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'birth_date', 'type' => 'date', 'required' => false],
            ['name' => 'birth_year', 'type' => 'text', 'required' => true],
            ['name' => 'gender', 'type' => 'select', 'required' => true],
            ['name' => 'person_class', 'type' => 'select', 'required' => true],
            ['name' => 'marital_status', 'type' => 'select', 'required' => false],
            ['name' => 'spouse_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'spouse_national_id_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'is_orphan', 'type' => 'bool', 'required' => false],
            ['name' => 'occupation', 'type' => 'select', 'required' => false],
            ['name' => 'occupation_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'school_stage', 'type' => 'select', 'required' => false],
            ['name' => 'school_grade_ar', 'type' => 'text', 'required' => false],
            ['name' => 'workplace_ar', 'type' => 'text', 'required' => false],
            ['name' => 'work_income', 'type' => 'text', 'required' => false],
            ['name' => 'sought_trade_ar', 'type' => 'text', 'required' => false],
            ['name' => 'has_certificate', 'type' => 'bool', 'required' => false],
            ['name' => 'certificate_ar', 'type' => 'text', 'required' => false],
            ['name' => 'experience_years', 'type' => 'text', 'required' => false],
            ['name' => 'can_teach_quran', 'type' => 'bool', 'required' => false],
            ['name' => 'pension_income', 'type' => 'text', 'required' => false],
            ['name' => 'condition_description_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'doctor_phone_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false],
            ['name' => 'is_quran_memorizer', 'type' => 'bool', 'required' => false],
            ['name' => 'skills_ar', 'type' => 'text', 'required' => false],
            ['name' => 'has_chronic_illness', 'type' => 'bool', 'required' => false],
            ['name' => 'chronic_illness_ar', 'type' => 'text', 'required' => false],
            ['name' => 'has_documented_condition', 'type' => 'bool', 'required' => false],
            ['name' => 'dependent', 'type' => 'bool', 'required' => false],
            ['name' => 'unable_to_earn', 'type' => 'bool', 'required' => false],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false],
        ]],
    ],

    'beneficiary.step_income' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'livelihood_means', 'type' => 'many', 'required' => false],
            ['name' => 'livelihood_means_other_ar', 'type' => 'text', 'required' => false],
        ]],
        ['table' => 'incomes', 'repeats' => true, 'relation' => 'incomes', 'fields' => [
            ['name' => 'source_type', 'type' => 'text', 'required' => true],
            ['name' => 'amount', 'type' => 'text', 'required' => true],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false],
            ['name' => 'recurrence', 'type' => 'select', 'required' => false],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false],
        ]],
    ],

    'beneficiary.step_housing' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'furnishing_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'situation_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'story_ar', 'type' => 'text_long', 'required' => false],
        ]],
        ['table' => 'housing', 'repeats' => false, 'fields' => [
            ['name' => 'housing_type', 'type' => 'select', 'required' => true],
            ['name' => 'type_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'monthly_rent', 'type' => 'text', 'required' => false],
            ['name' => 'rent_period', 'type' => 'select', 'required' => false],
            ['name' => 'habitable_rooms', 'type' => 'text', 'required' => false],
            ['name' => 'bathrooms', 'type' => 'text', 'required' => false],
            ['name' => 'has_kitchen', 'type' => 'bool', 'required' => false],
            ['name' => 'safety_band', 'type' => 'select', 'required' => false],
            ['name' => 'services_band', 'type' => 'select', 'required' => false],
            ['name' => 'eviction_band', 'type' => 'select', 'required' => false],
            ['name' => 'home_impression', 'type' => 'select', 'required' => false],
            ['name' => 'missing_items', 'type' => 'many', 'required' => false],
            ['name' => 'missing_items_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'landlord_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'landlord_phone_encrypted', 'type' => 'text', 'required' => false],
        ]],
    ],

    'beneficiary.step_health' => [
        ['table' => 'health_records', 'repeats' => true, 'relation' => 'healthRecords', 'fields' => [
            ['name' => 'condition', 'type' => 'select', 'required' => false],
            ['name' => 'severity_band', 'type' => 'select', 'required' => false],
            ['name' => 'economic_impact_band', 'type' => 'select', 'required' => false],
            ['name' => 'care_burden_band', 'type' => 'select', 'required' => false],
            ['name' => 'monthly_medical_cost', 'type' => 'text', 'required' => false],
            ['name' => 'ongoing_treatment', 'type' => 'bool', 'required' => false],
            ['name' => 'treatment_place_ar', 'type' => 'text', 'required' => false],
            ['name' => 'doctor_name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'doctor_phone_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'medicines_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'medicine_kinds', 'type' => 'many', 'required' => false],
            ['name' => 'medicine_kinds_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'description_ar', 'type' => 'text_long', 'required' => false],
        ]],
    ],

    'beneficiary.step_assets' => [
        ['table' => 'assets', 'repeats' => true, 'relation' => 'assets', 'fields' => [
            ['name' => 'kind', 'type' => 'select', 'required' => true],
            ['name' => 'kind_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'belongs_to', 'type' => 'select', 'required' => false],
            ['name' => 'necessity', 'type' => 'select', 'required' => false],
            ['name' => 'necessity_reason_ar', 'type' => 'text', 'required' => false],
            ['name' => 'estimated_value', 'type' => 'text', 'required' => false],
            ['name' => 'net_income', 'type' => 'text', 'required' => false],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false],
            ['name' => 'is_exploited', 'type' => 'bool', 'required' => false],
            ['name' => 'has_control', 'type' => 'bool', 'required' => false],
            ['name' => 'details_ar', 'type' => 'text_long', 'required' => false],
        ]],
        ['table' => 'livestock', 'repeats' => true, 'relation' => 'livestock', 'fields' => [
            ['name' => 'kind', 'type' => 'select', 'required' => true],
            ['name' => 'kind_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'head_count', 'type' => 'text', 'required' => false],
            ['name' => 'income_kind', 'type' => 'select', 'required' => false],
            ['name' => 'monthly_income', 'type' => 'text', 'required' => false],
            ['name' => 'is_stable', 'type' => 'bool', 'required' => false],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false],
        ]],
    ],

    'beneficiary.step_obligations' => [
        ['table' => 'caregivers', 'repeats' => true, 'relation' => 'caregivers', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => false],
            ['name' => 'relation', 'type' => 'select', 'required' => false],
            ['name' => 'relation_other_ar', 'type' => 'text', 'required' => false],
            ['name' => 'national_id_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'income_source_ar', 'type' => 'text', 'required' => false],
            ['name' => 'monthly_support', 'type' => 'text', 'required' => false],
            ['name' => 'smokes', 'type' => 'bool', 'required' => false],
            ['name' => 'neighbours_help', 'type' => 'bool', 'required' => false],
            ['name' => 'neighbours_support', 'type' => 'text', 'required' => false],
            ['name' => 'neighbours_relation', 'type' => 'text', 'required' => false],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false],
        ]],
        ['table' => 'debts', 'repeats' => true, 'relation' => 'debts', 'fields' => [
            ['name' => 'creditor_name_ar', 'type' => 'text', 'required' => true],
            ['name' => 'amount', 'type' => 'text', 'required' => true],
            ['name' => 'creditor_address_ar', 'type' => 'text', 'required' => false],
            ['name' => 'creditor_phone_encrypted', 'type' => 'text', 'required' => false],
            ['name' => 'months', 'type' => 'text', 'required' => false],
            ['name' => 'has_due_date', 'type' => 'bool', 'required' => false],
            ['name' => 'due_date', 'type' => 'date', 'required' => false],
            ['name' => 'nature_ar', 'type' => 'text', 'required' => false],
            ['name' => 'reason_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'is_essential', 'type' => 'bool', 'required' => false],
            ['name' => 'verification_method', 'type' => 'select', 'required' => false],
            ['name' => 'verification_note_ar', 'type' => 'text', 'required' => false],
        ]],
        ['table' => 'support_sources', 'repeats' => true, 'relation' => 'supportSources', 'fields' => [
            ['name' => 'name_ar', 'type' => 'text', 'required' => true],
            ['name' => 'kind', 'type' => 'select', 'required' => false],
            ['name' => 'amount', 'type' => 'text', 'required' => false],
            ['name' => 'is_confirmed', 'type' => 'bool', 'required' => false],
            ['name' => 'times_per_year', 'type' => 'text', 'required' => false],
            ['name' => 'purpose', 'type' => 'select', 'required' => false],
            ['name' => 'purpose_note_ar', 'type' => 'text', 'required' => false],
            ['name' => 'need_addition_id', 'type' => 'select', 'required' => false],
            ['name' => 'coverage_month', 'type' => 'date', 'required' => false],
            ['name' => 'paid_on', 'type' => 'date', 'required' => false],
            ['name' => 'notes_ar', 'type' => 'text_long', 'required' => false],
        ]],
    ],

    'beneficiary.step_proposal' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'livelihood_proposal_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'proposal_skills_ar', 'type' => 'text_long', 'required' => false],
            ['name' => 'proposal_cost', 'type' => 'text', 'required' => false],
            ['name' => 'surveyed_by_ar', 'type' => 'text', 'required' => false],
        ]],
    ],

    'beneficiary.step_consents' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'donor_visit_consent', 'type' => 'bool', 'required' => false],
            ['name' => 'donor_visit_consent_on', 'type' => 'date', 'required' => false],
            ['name' => 'privacy_policy_seen', 'type' => 'bool', 'required' => false],
            ['name' => 'privacy_consent', 'type' => 'bool', 'required' => false],
            ['name' => 'privacy_consent_on', 'type' => 'date', 'required' => false],
            ['name' => 'privacy_policy_version', 'type' => 'text', 'required' => false],
            ['name' => 'declaration_on', 'type' => 'date', 'required' => false],
        ]],
    ],

    'beneficiary.step_urgency' => [
        ['table' => 'beneficiaries', 'repeats' => false, 'fields' => [
            ['name' => 'declared_monthly_income', 'type' => 'text', 'required' => false],
        ]],
    ],

];
