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

                            <template x-if="['text', 'tags', 'many'].includes(field.type)">
                                <input type="text" class="field" :id="`f-${field.name}`"
                                       x-model="values[group.table][field.name]">
                            </template>
                        </div>
                    </template>

                    {{-- T-354 — the house itself.

                         `latitude` and `longitude` are the two hidden fields
                         in the schema, and until now the renderer drew them as
                         text boxes: a delegate standing in a village was being
                         asked to type their own coordinates. They are filled
                         by the telephone or they are left empty, exactly as
                         the visit's location is, and the file is saved and
                         sent either way. --}}
                    <template x-if="group.fields.some(f => f.name === 'latitude')">
                        <div class="mt-3 rounded-xl p-3" style="background: var(--page);">
                            <div class="flex items-center justify-between gap-3">
                                <p class="text-sm">{{ __('sanabel.field.home_location') }}</p>

                                <button type="button" class="btn-secondary !py-1 text-xs"
                                        :disabled="locating" @click="locateHome()"
                                        x-text="locating ? @js(__('sanabel.field.locating')) : @js(__('sanabel.field.locate_home'))"></button>
                            </div>

                            <p class="mt-2 text-xs" style="color: var(--text-muted);"
                               x-text="values.beneficiaries?.latitude
                                   ? @js(__('sanabel.field.located_home'))
                                   : @js(__('sanabel.field.home_location_help'))"></p>

                            <button type="button" class="mt-2 text-xs underline" x-cloak
                                    x-show="values.beneficiaries?.latitude"
                                    @click="clearHomeLocation()">
                                {{ __('sanabel.field.clear_home_location') }}
                            </button>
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

                                        {{-- A hidden field is hidden inside a
                                             repeating row as well: the one
                                             branch that drew one as a text box
                                             was asking a delegate to type
                                             coordinates (T-354). --}}
                                        <template x-if="['text', 'tags', 'many'].includes(field.type)">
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

    {{-- T-354 — the papers, on the last page.

         Here rather than beside a field because they belong to the family and
         not to an answer: an identity card, a lease, a medical report, the
         room itself. The two numbers are the server's, and the same two are
         checked again there — a rooted telephone can be told any limit. --}}
    <div class="mt-4 rounded-2xl p-4" style="background: var(--card); border: 1px solid var(--border);"
         x-show="stepIndex === schema.steps.length - 1" x-cloak>
        <div class="flex items-center justify-between gap-3">
            <h3 class="text-sm font-semibold">{{ __('sanabel.field.attachments') }}</h3>
            <span class="text-xs" style="color: var(--text-muted);"
                  x-text="@js(__('sanabel.field.attachments_held', ['held' => ':h', 'room' => ':r']))
                      .replace(':h', papers.length).replace(':r', limits.attachments_per_family)"></span>
        </div>

        <p class="mt-1 text-xs" style="color: var(--text-muted);"
           x-text="@js(__('sanabel.field.attachments_help', ['count' => ':c', 'mb' => ':m']))
               .replace(':c', limits.attachments_per_family)
               .replace(':m', Math.round(limits.attachment_max_bytes / 1024 / 1024))"></p>

        <ul class="mt-3 space-y-2" x-show="papers.length" x-cloak>
            <template x-for="paper in papers" :key="paper.id">
                <li class="flex items-center justify-between gap-3 rounded-xl p-2"
                    style="background: var(--page);">
                    <span class="truncate text-xs" x-text="paper.name"></span>

                    <button type="button" class="text-xs underline" @click="dropPaper(paper.id)">
                        {{ __('sanabel.field.attachment_remove') }}
                    </button>
                </li>
            </template>
        </ul>

        {{-- `capture` asks the telephone for its camera and nothing stops a
             delegate choosing a file instead, which is what a lease scanned
             at the office already is. --}}
        <label class="btn-secondary mt-3 w-full cursor-pointer justify-center text-sm"
               x-show="papers.length < limits.attachments_per_family">
            {{ __('sanabel.field.add_attachment') }}
            <input type="file" class="hidden" accept="image/*,application/pdf" multiple
                   capture="environment" @change="attachPapers($event)">
        </label>

        <div class="mt-3 flex items-center justify-between gap-3">
            <label class="flex items-center gap-2 text-xs">
                <input type="checkbox" :checked="wifiOnly" @change="toggleWifiOnly()">
                {{ __('sanabel.field.attachments_wifi_only') }}
            </label>

            <button type="button" class="btn-secondary !py-1 text-xs"
                    :disabled="! online || sendingPapers || ! papersWaiting"
                    @click="sendPapersNow(true)"
                    x-text="sendingPapers
                        ? @js(__('sanabel.field.attachments_sending'))
                        : @js(__('sanabel.field.attachments_send_now'))"></button>
        </div>

        <p class="mt-2 text-xs" style="color: var(--text-muted);" x-show="wifiOnly" x-cloak>
            {{ __('sanabel.field.attachments_wifi_help') }}
        </p>
    </div>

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
