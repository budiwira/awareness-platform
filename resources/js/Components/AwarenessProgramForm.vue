<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { BaseAlert } from '@/Components';

const props = defineProps({ options: { type: Object, required: true }, initial: { type: Object, default: null }, action: { type: String, required: true }, method: { type: String, default: 'post' } });
const step = ref(1); const search = ref(''); const unitSearch = ref(''); const stepError = ref('');
const steps = ['Detail', 'Target', 'Course', 'Jadwal', 'Tinjau'];
const localInput = (value) => { if (!value) return ''; const date = new Date(value); return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16); };
const form = useForm({
    name: props.initial?.name ?? '', description: props.initial?.description ?? '',
    target_type: props.initial?.target_type ?? 'all_learners', organizational_unit_ids: props.initial?.organizational_unit_ids ?? [],
    completion_policy: props.initial?.completion_policy ?? 'accept_existing_completion',
    course_ids: props.initial?.courses?.map((course) => course.course_id) ?? [], start_at: localInput(props.initial?.start_at), due_at: localInput(props.initial?.due_at),
});
const courseMap = computed(() => new Map(props.options.courses.map((course) => [course.id, course])));
const selectedCourses = computed(() => form.course_ids.map((id) => courseMap.value.get(id)).filter(Boolean));
const availableCourses = computed(() => { const term = search.value.trim().toLocaleLowerCase('id-ID'); return props.options.courses.filter((course) => !form.course_ids.includes(course.id) && (!term || `${course.title} ${course.code} ${course.description ?? ''}`.toLocaleLowerCase('id-ID').includes(term))); });
const visibleUnits = computed(() => { const term = unitSearch.value.trim().toLocaleLowerCase('id-ID'); return props.options.organizational_units.filter((unit) => !term || `${unit.name} ${unit.code}`.toLocaleLowerCase('id-ID').includes(term)); });
const selectedUnits = computed(() => props.options.organizational_units.filter((unit) => form.organizational_unit_ids.includes(unit.id)));
const participantCount = computed(() => form.target_type === 'all_learners' ? props.options.target_preview.all_count : selectedUnits.value.reduce((sum, unit) => sum + unit.eligible_count, 0));
const addCourse = (id) => { form.course_ids.push(id); stepError.value = ''; };
const removeCourse = (id) => { form.course_ids = form.course_ids.filter((value) => value !== id); };
const move = (index, direction) => { const target = index + direction; if (target < 0 || target >= form.course_ids.length) return; [form.course_ids[index], form.course_ids[target]] = [form.course_ids[target], form.course_ids[index]]; };
const chooseTarget = (type) => { form.target_type = type; if (type === 'all_learners') form.organizational_unit_ids = []; };
const toggleUnit = (id) => { form.organizational_unit_ids = form.organizational_unit_ids.includes(id) ? form.organizational_unit_ids.filter((value) => value !== id) : [...form.organizational_unit_ids, id]; };
const next = () => {
    stepError.value = '';
    if (step.value === 1 && !form.name.trim()) stepError.value = 'Nama Program wajib diisi.';
    if (step.value === 2 && form.target_type === 'organizational_units' && !form.organizational_unit_ids.length) stepError.value = 'Pilih setidaknya satu Unit organisasi.';
    if (step.value === 2 && participantCount.value === 0) stepError.value = 'Tidak ada learner yang memenuhi syarat untuk target Program ini.';
    if (step.value === 3 && form.course_ids.length === 0) stepError.value = 'Pilih setidaknya satu Course.';
    if (step.value === 4 && (!form.start_at || !form.due_at)) stepError.value = 'Lengkapi waktu mulai dan jatuh tempo.';
    if (!stepError.value) step.value = Math.min(5, step.value + 1);
};
const submit = () => { if (form.processing) return; const options = { preserveScroll: true }; props.method === 'put' ? form.put(props.action, options) : form.post(props.action, options); };
const formatter = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const date = (value) => value ? formatter.format(new Date(value)) : 'Belum diatur';
</script>

<template>
    <section class="card mt-6 overflow-hidden fade-in">
        <ol class="grid grid-cols-2 border-b sm:grid-cols-5" style="border-color:var(--line)" aria-label="Tahap pembuatan Program"><li v-for="(label,index) in steps" :key="label" class="relative px-3 py-4 text-sm font-semibold" :class="step===index+1?'t-ink':'t-muted'" :aria-current="step===index+1?'step':undefined"><span class="mr-2 inline-grid h-7 w-7 place-items-center rounded-full text-xs" :style="step>=index+1?'background:var(--brand);color:var(--white)':'background:var(--surface-2)'">{{ index+1 }}</span>{{ label }}<span v-if="step===index+1" class="absolute inset-x-0 bottom-0 h-0.5" style="background:var(--brand)"></span></li></ol>
        <form class="p-5 sm:p-8" @submit.prevent="submit">
            <BaseAlert v-if="stepError" variant="warning" title="Lengkapi tahap ini" class="mb-5">{{ stepError }}</BaseAlert>
            <BaseAlert v-if="Object.keys(form.errors).length" variant="danger" title="Draft belum tersimpan" class="mb-5">{{ Object.values(form.errors)[0] }}</BaseAlert>

            <fieldset v-if="step===1" class="space-y-5"><legend class="font-display text-xl font-semibold t-ink">Identitas Program</legend><p class="text-sm t-muted">Berikan konteks yang jelas bagi administrator yang meninjau Program.</p><div><label for="program-name" class="text-sm font-semibold t-ink">Nama Program</label><input id="program-name" v-model="form.name" class="input mt-2" maxlength="160" required></div><div><label for="program-description" class="text-sm font-semibold t-ink">Deskripsi <span class="font-normal t-muted">(opsional)</span></label><textarea id="program-description" v-model="form.description" class="input mt-2 min-h-32" maxlength="5000"></textarea></div></fieldset>

            <fieldset v-else-if="step===2"><legend class="font-display text-xl font-semibold t-ink">Siapa yang harus mengikuti pelatihan ini?</legend><p class="mt-2 text-sm t-muted">Preview ini bersifat advisory. Cohort authoritative dibekukan oleh server saat Program dijadwalkan.</p><div class="mt-5 grid gap-3 sm:grid-cols-2"><button type="button" class="target-choice" :class="{selected:form.target_type==='all_learners'}" @click="chooseTarget('all_learners')"><strong>Semua learner</strong><span>{{ options.target_preview.all_count }} learner memenuhi syarat</span></button><button type="button" class="target-choice" :class="{selected:form.target_type==='organizational_units'}" @click="chooseTarget('organizational_units')"><strong>Organizational Unit tertentu</strong><span>Pilih Unit aktif dalam organisasi ini</span></button></div><div v-if="form.target_type==='organizational_units'" class="mt-5 rounded-2xl border p-4" style="border-color:var(--line)"><label for="unit-search" class="text-sm font-semibold t-ink">Cari Unit organisasi</label><input id="unit-search" v-model="unitSearch" type="search" class="input mt-2" placeholder="Nama atau kode Unit"><div class="mt-4 grid gap-2 sm:grid-cols-2"><button v-for="unit in visibleUnits" :key="unit.id" type="button" class="unit-choice" :class="{selected:form.organizational_unit_ids.includes(unit.id)}" :aria-pressed="form.organizational_unit_ids.includes(unit.id)" @click="toggleUnit(unit.id)"><span><strong>{{ unit.name }}</strong><small>{{ unit.code }}</small></span><b>{{ unit.eligible_count }}</b></button></div></div><div class="mt-5 rounded-2xl p-4" style="background:var(--surface-2)"><p class="text-sm font-semibold t-ink">Preview target</p><template v-if="form.target_type==='all_learners'"><p class="mt-2 text-sm t-muted">{{ options.target_preview.all_count }} learner memenuhi syarat</p><p class="mt-1 text-xs t-muted">Belum ditetapkan: {{ options.target_preview.unassigned_count }}</p></template><ul v-else class="mt-2 space-y-1 text-sm"><li v-for="unit in selectedUnits" :key="unit.id" class="flex justify-between gap-4"><span class="t-muted">{{ unit.name }}</span><span class="tabular-nums t-ink">{{ unit.eligible_count }}</span></li></ul><p class="mt-3 flex justify-between border-t pt-3 font-semibold t-ink" style="border-color:var(--line)"><span>Total</span><span class="tabular-nums">{{ participantCount }}</span></p></div></fieldset>

            <fieldset v-else-if="step===3">
                <legend class="font-display text-xl font-semibold t-ink">Pilih dan urutkan Course</legend>
                <p class="mt-2 text-sm t-muted">Server mem-pin versi terbit yang tepat saat Program dijadwalkan.</p>
                <div class="mt-5 grid gap-5 lg:grid-cols-2">
                    <div class="rounded-2xl border p-4" style="border-color:var(--line)">
                        <label for="course-search" class="text-sm font-semibold t-ink">Cari Course tersedia</label>
                        <input id="course-search" v-model="search" type="search" class="input mt-2">
                        <div class="mt-4 max-h-80 space-y-3 overflow-y-auto">
                            <button v-for="course in availableCourses" :key="course.id" type="button" class="program-choice w-full rounded-xl border p-4 text-left" style="border-color:var(--line)" @click="addCourse(course.id)"><span class="block font-semibold t-ink">{{ course.title }}</span><span class="mt-1 block text-xs t-muted">{{ course.code }}</span></button>
                            <p v-if="!availableCourses.length" class="text-sm t-muted">Tidak ada Course lain yang cocok.</p>
                        </div>
                    </div>
                    <div class="rounded-2xl border p-4" style="border-color:var(--line)">
                        <h3 class="text-sm font-semibold t-ink">Urutan Program</h3>
                        <article v-for="(course,index) in selectedCourses" :key="course.id" class="mt-3 flex items-center gap-3 rounded-xl border p-3" style="border-color:var(--line)">
                            <span class="tabular-nums t-muted">{{ index+1 }}</span><p class="min-w-0 flex-1 truncate text-sm font-semibold t-ink">{{ course.title }}</p>
                            <button type="button" class="icon-button" :disabled="index===0" :aria-label="`Naikkan ${course.title}`" @click="move(index,-1)"><svg aria-hidden="true" viewBox="0 0 20 20" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m5 12.5 5-5 5 5" stroke-linecap="round" stroke-linejoin="round" /></svg></button>
                            <button type="button" class="icon-button" :disabled="index===selectedCourses.length-1" :aria-label="`Turunkan ${course.title}`" @click="move(index,1)"><svg aria-hidden="true" viewBox="0 0 20 20" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m5 7.5 5 5 5-5" stroke-linecap="round" stroke-linejoin="round" /></svg></button>
                            <button type="button" class="icon-button" :aria-label="`Hapus ${course.title}`" @click="removeCourse(course.id)"><svg aria-hidden="true" viewBox="0 0 20 20" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m6.5 6.5 7 7m0-7-7 7" stroke-linecap="round" /></svg></button>
                        </article>
                    </div>
                </div>
            </fieldset>

            <fieldset v-else-if="step===4" class="space-y-5"><legend class="font-display text-xl font-semibold t-ink">Jadwal dan siklus Program</legend><p class="text-sm t-muted">CourseAssignment baru dibuat saat waktu mulai tercapai, bukan saat scheduling.</p><div class="grid gap-5 sm:grid-cols-2"><div><label for="program-start" class="text-sm font-semibold t-ink">Mulai</label><input id="program-start" v-model="form.start_at" type="datetime-local" class="input mt-2" required></div><div><label for="program-due" class="text-sm font-semibold t-ink">Jatuh tempo</label><input id="program-due" v-model="form.due_at" type="datetime-local" class="input mt-2" required></div></div><div><p class="text-sm font-semibold t-ink">Kebijakan penyelesaian</p><div class="mt-3 grid gap-3 sm:grid-cols-2"><button type="button" class="target-choice" :class="{selected:form.completion_policy==='accept_existing_completion'}" :aria-pressed="form.completion_policy==='accept_existing_completion'" @click="form.completion_policy='accept_existing_completion'"><strong>Terima penyelesaian yang ada</strong><span>Penyelesaian versi Course yang tepat dapat memenuhi Program ini.</span></button><button type="button" class="target-choice" :class="{selected:form.completion_policy==='require_fresh_completion'}" :aria-pressed="form.completion_policy==='require_fresh_completion'" @click="form.completion_policy='require_fresh_completion'"><strong>Wajib penyelesaian baru</strong><span>Riwayat lama tidak memenuhi siklus ini; pekerjaan aktif yang tepat tetap digunakan.</span></button></div><p class="mt-2 text-xs t-muted">Kebijakan terkunci setelah Program dijadwalkan.</p></div></fieldset>

            <section v-else aria-labelledby="review-title"><h2 id="review-title" class="font-display text-xl font-semibold t-ink">Tinjau Program</h2><p class="mt-2 text-sm t-muted">Cohort participant dan kebijakan penyelesaian akan dikunci ketika Program dijadwalkan.</p><dl class="mt-6 grid gap-4 sm:grid-cols-2"><div class="review-card"><dt>Target</dt><dd>{{ form.target_type==='all_learners'?'Semua learner':selectedUnits.map(unit=>unit.name).join(', ') }}</dd></div><div class="review-card"><dt>Participants</dt><dd>{{ participantCount }} eligible learner</dd></div><div class="review-card"><dt>Courses</dt><dd>{{ selectedCourses.length }}</dd></div><div class="review-card"><dt>Kebijakan penyelesaian</dt><dd>{{ form.completion_policy==='require_fresh_completion'?'Wajib penyelesaian baru':'Terima penyelesaian yang ada' }}</dd></div><div class="review-card sm:col-span-2"><dt>Jadwal</dt><dd>{{ date(form.start_at) }} – {{ date(form.due_at) }}</dd></div></dl></section>

            <div class="mt-8 flex justify-between gap-3 border-t pt-5" style="border-color:var(--line)"><button v-if="step>1" type="button" class="btn btn-secondary" :disabled="form.processing" @click="step--">Kembali</button><span v-else></span><button v-if="step<5" type="button" class="btn btn-primary" @click="next">Lanjut</button><button v-else type="submit" class="btn btn-primary" :disabled="form.processing">{{ form.processing?'Menyimpan…':'Simpan Draft' }}</button></div>
        </form>
    </section>
</template>

<style scoped>
.target-choice,.unit-choice,.program-choice,.icon-button{transition:transform 160ms ease,background-color 160ms ease,border-color 160ms ease}.target-choice{display:flex;min-height:92px;flex-direction:column;align-items:flex-start;border:1px solid var(--line);border-radius:1rem;padding:1rem;text-align:left}.target-choice span,.unit-choice small{margin-top:.3rem;color:var(--muted);font-size:.75rem}.target-choice:hover,.unit-choice:hover,.program-choice:hover,.icon-button:hover:not(:disabled){border-color:var(--brand);background:var(--surface-2)}.target-choice.selected,.unit-choice.selected{border-color:var(--brand);background:var(--brand-soft)}.target-choice:focus-visible,.unit-choice:focus-visible,.program-choice:focus-visible,.icon-button:focus-visible{outline:2px solid var(--brand);outline-offset:2px}.target-choice:active,.unit-choice:active,.program-choice:active,.icon-button:active:not(:disabled){transform:translateY(1px)}.unit-choice{display:flex;min-height:54px;align-items:center;justify-content:space-between;gap:1rem;border:1px solid var(--line);border-radius:.85rem;padding:.75rem;text-align:left}.unit-choice span{display:flex;flex-direction:column}.icon-button{display:inline-grid;min-height:44px;min-width:44px;place-items:center;border-radius:.75rem}.icon-button:disabled{opacity:.35}.review-card{border-radius:1rem;background:var(--surface-2);padding:1rem}.review-card dt{font-size:.75rem;font-weight:700;text-transform:uppercase;color:var(--muted)}.review-card dd{margin-top:.45rem;color:var(--ink);font-weight:600}@media(prefers-reduced-motion:reduce){.target-choice,.unit-choice,.program-choice,.icon-button{transition:none}}
</style>
