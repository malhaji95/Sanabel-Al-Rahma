{{--
    T-349 — the family file, drawn from a description rather than written out.

    One hundred and eighty-six fields across ten steps, and not one of them is
    named in this file. The shape arrives from `/api/field/form` (T-347), is
    kept on the device, and is walked here: a step, its groups, their fields,
    each drawn by its type. A field the association adds to the study appears
    here the day the schema says so, with nothing to edit in the markup.

    That is the point of the schema being data. A second hand-written copy of
    the study would be a second thing to keep in step with the first, and the
    one that drifted would be the one a delegate is holding in a village.
--}}
{{--
    `x-if` and not `x-show`: with `x-show` Alpine still evaluates every binding
    inside, and the bindings read `values[table][field]` for tables that have
    no object until a file is opened. The form was throwing a TypeError per
    field on a page where it was not even visible.
--}}
<template x-if="mode === 'family' && schema.steps.length">
<section data-testid="family-form" class="space-y-5">

    {{-- Where we are, and how far there is to go. --}}
    <div class="card space-y-3">
        <div class="flex items-center justify-between gap-3">
            <p class="font-medium" x-text="currentStep?.label"></p>
            <p class="tabular text-sm" style="color: var(--text-muted);"
               x-text="`${stepIndex + 1} / ${schema.steps.length}`"></p>
        </div>

        <div class="h-1.5 w-full overflow-hidden rounded-full" style="background-color: var(--border);">
            <div class="h-full rounded-full transition-all"
                 :style="`width: ${((stepIndex + 1) / schema.steps.length) * 100}%; background-color: var(--accent);`"></div>
        </div>
    </div>

    {{-- The groups of this step: the family's own fields, then each list. --}}
    <template x-for="group in currentStep.groups" :key="group.table + (group.relation || '')">
        <div class="card space-y-4">

            <template x-if="! group.repeats">
                <div class="grid gap-4 sm:grid-cols-2">
                    <template x-for="field in group.fields" :key="field.name">
                        <div :class="field.type === 'text_long' ? 'sm:col-span-2' : ''">
                            <label class="field-label" :for="`f-${field.name}`">
                                <span x-text="labelFor(field)"></span>
                                <span x-show="field.required" style="color: var(--meter-low);">*</span>
                            </label>

                            {{-- Drawn by type. A select reads its options from
                                 the lists the schema brought with it, so the
                                 words are the association's own and no list is
                                 written twice. --}}
                            <template x-if="field.type === 'select'">
                                <select class="field" :id="`f-${field.name}`"
                                        x-model="values[group.table][field.name]">
                                    <option value="">—</option>
                                    <template x-for="(label, key) in optionsFor(field)" :key="key">
                                        <option :value="key" x-text="label"></option>
                                    </template>
                                </select>
                            </template>

                            <template x-if="field.type === 'bool'">
                                <label class="flex items-center gap-2 py-2 text-sm">
                                    <input type="checkbox" class="rounded" style="accent-color: var(--accent);"
                                           :id="`f-${field.name}`"
                                           x-model="values[group.table][field.name]">
                                    <span x-text="labelFor(field)"></span>
                                </label>
                            </template>

                            <template x-if="field.type === 'text_long'">
                                <textarea class="field" rows="3" :id="`f-${field.name}`"
                                          x-model="values[group.table][field.name]"></textarea>
                            </template>

                            <template x-if="field.type === 'date'">
                                <input type="date" class="field" :id="`f-${field.name}`"
                                       x-model="values[group.table][field.name]">
                            </template>

                            <template x-if="['text', 'tags', 'many', 'hidden'].includes(field.type)">
                                <input type="text" class="field" :id="`f-${field.name}`"
                                       x-model="values[group.table][field.name]">
                            </template>
                        </div>
                    </template>
                </div>
            </template>

            {{-- A repeating list: the household's members, its debts, its
                 animals. Added and removed in the house, with no network to
                 ask whether a row is allowed. --}}
            <template x-if="group.repeats">
                <div class="space-y-3">
                    <p class="font-medium" x-text="group.label"></p>

                    <template x-for="(row, index) in rows(group)" :key="index">
                        <div class="rounded-lg border p-3" style="border-color: var(--border);">
                            <div class="mb-2 flex items-center justify-between">
                                <span class="text-xs" style="color: var(--text-muted);"
                                      x-text="`${index + 1}`"></span>

                                <button type="button" class="btn-secondary !px-2 !py-1 text-xs"
                                        @click="removeRow(group, index)">
                                    {{ __('sanabel.field.remove_row') }}
                                </button>
                            </div>

                            <div class="grid gap-3 sm:grid-cols-2">
                                <template x-for="field in group.fields" :key="field.name">
                                    <div :class="field.type === 'text_long' ? 'sm:col-span-2' : ''">
                                        <label class="field-label text-xs">
                                            <span x-text="labelFor(field)"></span>
                                            <span x-show="field.required" style="color: var(--meter-low);">*</span>
                                        </label>

                                        <template x-if="field.type === 'select'">
                                            <select class="field" x-model="row[field.name]">
                                                <option value="">—</option>
                                                <template x-for="(label, key) in optionsFor(field)" :key="key">
                                                    <option :value="key" x-text="label"></option>
                                                </template>
                                            </select>
                                        </template>

                                        <template x-if="field.type === 'bool'">
                                            <input type="checkbox" class="rounded" style="accent-color: var(--accent);"
                                                   x-model="row[field.name]">
                                        </template>

                                        <template x-if="field.type === 'text_long'">
                                            <textarea class="field" rows="2" x-model="row[field.name]"></textarea>
                                        </template>

                                        <template x-if="field.type === 'date'">
                                            <input type="date" class="field" x-model="row[field.name]">
                                        </template>

                                        <template x-if="['text', 'tags', 'many', 'hidden'].includes(field.type)">
                                            <input type="text" class="field" x-model="row[field.name]">
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>

                    <button type="button" class="btn-secondary w-full justify-center text-sm"
                            @click="addRow(group)">
                        {{ __('sanabel.field.add_row') }}
                    </button>
                </div>
            </template>
        </div>
    </template>

    {{-- Saved on every move, because the house is where the connection ends
         and the back button is a page (T-331 taught us that on the desk). --}}
    <div class="flex items-center justify-between gap-3">
        <button type="button" class="btn-secondary" @click="previousStep()" x-show="stepIndex > 0">
            {{ __('sanabel.field.previous_step') }}
        </button>

        <button type="button" class="btn-primary ms-auto" @click="nextStep()"
                x-show="stepIndex < schema.steps.length - 1">
            {{ __('sanabel.field.next_step') }}
        </button>

        <button type="button" class="btn-primary ms-auto" @click="finishFamily()"
                x-show="stepIndex === schema.steps.length - 1">
            {{ __('sanabel.field.finish_family') }}
        </button>
    </div>
</section>
</template>
