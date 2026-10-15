<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import BaseAlert from '@/Components/BaseAlert.vue';
import BaseBadge from '@/Components/BaseBadge.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import BaseTextarea from '@/Components/BaseTextarea.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';

const props = defineProps({ course: Object, module: Object, item: Object, readiness: { type: Object, default: null } });
const clone = (value) => JSON.parse(JSON.stringify(value ?? []));
const scenes = ref(clone(props.item.case_study?.scenes));
const error = ref('');
const editingScene = ref(null);
const editingOption = ref(null);
const deletingScene = ref(null);
const busy = ref(false);

watch(() => props.item.case_study?.scenes, (value) => { scenes.value = clone(value); }, { deep: true });

const readinessIssues = computed(() => (props.readiness?.blocking_errors ?? []).filter((issue) => Number(issue.context?.learning_item_id) === Number(props.item.id)));
const itemIssues = computed(() => readinessIssues.value.filter((issue) => !issue.context?.scene_id));
const sceneIssues = (scene) => readinessIssues.value.filter((issue) => Number(issue.context?.scene_id) === Number(scene.id));
const qualityLabel = { best: 'Best', acceptable: 'Acceptable', poor: 'Poor' };

const freshOptions = () => [
    { option_text: '', quality: 'best', feedback: '' },
    { option_text: '', quality: 'acceptable', feedback: '' },
];
const sceneForm = useForm({ situation: '', options: freshOptions() });
const sceneEditForm = useForm({ situation: '' });
const optionForm = useForm({ option_text: '', quality: 'acceptable', feedback: '' });

const args = (...extra) => [props.course.id, props.module.id, props.item.id, ...extra];
const firstError = (errors, fallback) => Object.values(errors ?? {}).flat()[0] ?? fallback;
const requestOptions = (onSuccess, fallback, onError = null) => ({
    preserveScroll: true,
    only: ['curriculum', 'readiness'],
    onSuccess,
    onError: (errors) => { error.value = firstError(errors, fallback); onError?.(); },
    onFinish: () => { busy.value = false; },
});

function addDraftOption() {
    if (sceneForm.options.length < 4) sceneForm.options.push({ option_text: '', quality: 'poor', feedback: '' });
}
function removeDraftOption(index) {
    if (sceneForm.options.length <= 2) return;
    const removedBest = sceneForm.options[index].quality === 'best';
    sceneForm.options.splice(index, 1);
    if (removedBest) sceneForm.options[0].quality = 'best';
}
function chooseDraftBest(index) {
    sceneForm.options = sceneForm.options.map((option, optionIndex) => ({
        ...option,
        quality: optionIndex === index ? 'best' : (option.quality === 'best' ? 'acceptable' : option.quality),
    }));
}
function createScene() {
    if (busy.value) return;
    busy.value = true; error.value = '';
    sceneForm.post(route('platform.courses.items.case-study.scenes.store', args()), requestOptions(() => {
        sceneForm.reset(); sceneForm.options = freshOptions();
    }, 'Adegan gagal ditambahkan.'));
}
function beginSceneEdit(scene) { editingScene.value = scene.id; sceneEditForm.situation = scene.situation; error.value = ''; }
function updateScene(scene) {
    if (busy.value) return;
    busy.value = true;
    sceneEditForm.patch(route('platform.courses.items.case-study.scenes.update', args(scene.id)), requestOptions(() => { editingScene.value = null; }, 'Adegan gagal diperbarui.'));
}
function confirmDeleteScene() {
    if (!deletingScene.value || busy.value) return;
    busy.value = true;
    router.delete(route('platform.courses.items.case-study.scenes.destroy', args(deletingScene.value.id)), requestOptions(() => { deletingScene.value = null; }, 'Adegan gagal dihapus.'));
}
function reorderScene(index, direction) {
    const target = index + direction; if (target < 0 || target >= scenes.value.length || busy.value) return;
    const previous = [...scenes.value]; const next = [...scenes.value]; [next[index], next[target]] = [next[target], next[index]]; scenes.value = next; busy.value = true;
    router.put(route('platform.courses.items.case-study.scenes.reorder', args()), { scene_ids: next.map((scene) => scene.id) }, requestOptions(() => {}, 'Urutan adegan gagal disimpan.', () => { scenes.value = previous; }));
}
function beginOption(scene, option = null) {
    editingOption.value = { sceneId: scene.id, optionId: option?.id ?? null };
    optionForm.option_text = option?.option_text ?? '';
    optionForm.quality = option?.quality === 'best' ? 'best' : (option?.quality ?? 'acceptable');
    optionForm.feedback = option?.feedback ?? '';
    optionForm.clearErrors(); error.value = '';
}
function cancelOption() { editingOption.value = null; optionForm.reset(); }
function saveOption(scene) {
    if (busy.value) return;
    busy.value = true;
    const optionId = editingOption.value?.optionId;
    const routeName = optionId ? 'platform.courses.items.case-study.options.update' : 'platform.courses.items.case-study.options.store';
    const routeArgs = optionId ? args(scene.id, optionId) : args(scene.id);
    const method = optionId ? 'patch' : 'post';
    optionForm[method](route(routeName, routeArgs), requestOptions(cancelOption, 'Opsi gagal disimpan.'));
}
function chooseBest(scene, option) {
    if (option.quality === 'best' || busy.value) return;
    busy.value = true; error.value = '';
    const qualities = Object.fromEntries(scene.options.map((candidate) => [candidate.id, candidate.id === option.id ? 'best' : (candidate.quality === 'best' ? 'acceptable' : candidate.quality)]));
    router.put(route('platform.courses.items.case-study.options.qualities', args(scene.id)), { qualities }, requestOptions(() => {}, 'Best response gagal diperbarui.'));
}
function reorderOption(scene, index, direction) {
    const target = index + direction; if (target < 0 || target >= scene.options.length || busy.value) return;
    busy.value = true;
    const next = [...scene.options]; [next[index], next[target]] = [next[target], next[index]];
    router.put(route('platform.courses.items.case-study.options.reorder', args(scene.id)), { option_ids: next.map((option) => option.id) }, requestOptions(() => {}, 'Urutan opsi gagal disimpan.'));
}
function deleteOption(scene, option) {
    if (busy.value || scene.options.length <= 2 || option.quality === 'best') return;
    busy.value = true;
    router.delete(route('platform.courses.items.case-study.options.destroy', args(scene.id, option.id)), requestOptions(() => {}, 'Opsi gagal dihapus.'));
}
</script>

<template>
    <div class="space-y-5 border-t pt-5" style="border-color:var(--line)">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div><h3 class="font-display text-lg t-ink">Adegan dan respons</h3><p class="mt-1 text-sm t-muted">Setiap adegan memiliki 2–4 opsi dan tepat satu Best response.</p></div>
            <BaseBadge :variant="readinessIssues.length ? 'warning' : 'completed'">{{ readinessIssues.length ? 'Belum siap terbit' : 'Siap terbit' }}</BaseBadge>
        </div>
        <BaseAlert v-if="error" variant="danger">{{ error }}</BaseAlert>
        <BaseAlert v-if="itemIssues.length" variant="warning"><ul class="list-disc space-y-1 pl-5"><li v-for="issue in itemIssues" :key="issue.code">{{ issue.message }}</li></ul></BaseAlert>

        <article v-for="(scene, sceneIndex) in scenes" :key="scene.id" class="case-scene" :aria-labelledby="`case-scene-${scene.id}`">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0"><p class="text-xs font-semibold uppercase tracking-wide" style="color:var(--brand-contrast)">Adegan {{ sceneIndex + 1 }}</p><h4 :id="`case-scene-${scene.id}`" class="mt-1 font-semibold leading-6 t-ink">{{ scene.situation }}</h4></div>
                <div class="flex flex-wrap gap-2"><BaseButton size="sm" variant="ghost" :disabled="sceneIndex === 0 || busy" :aria-label="`Pindahkan adegan ${sceneIndex + 1} ke atas`" @click="reorderScene(sceneIndex, -1)">Naik</BaseButton><BaseButton size="sm" variant="ghost" :disabled="sceneIndex === scenes.length - 1 || busy" :aria-label="`Pindahkan adegan ${sceneIndex + 1} ke bawah`" @click="reorderScene(sceneIndex, 1)">Turun</BaseButton><BaseButton size="sm" variant="secondary" @click="beginSceneEdit(scene)">Edit situasi</BaseButton><BaseButton size="sm" variant="danger" @click="deletingScene = scene">Hapus</BaseButton></div>
            </div>
            <div v-if="editingScene === scene.id" class="mt-4 rounded-2xl p-4" style="background:var(--surface-2)"><BaseTextarea :id="`scene-${scene.id}-situation`" v-model="sceneEditForm.situation" label="Situasi" /><div class="mt-3 flex flex-wrap justify-end gap-2"><BaseButton variant="ghost" @click="editingScene = null">Batal</BaseButton><BaseButton :loading="busy" @click="updateScene(scene)">Simpan situasi</BaseButton></div></div>
            <BaseAlert v-if="sceneIssues(scene).length" class="mt-4" variant="warning"><ul class="list-disc space-y-1 pl-5"><li v-for="issue in sceneIssues(scene)" :key="issue.code">{{ issue.message }}</li></ul></BaseAlert>
            <fieldset class="mt-5 space-y-3"><legend class="text-sm font-semibold t-ink">Opsi respons — pilih satu Best response</legend>
                <div v-for="(option, optionIndex) in scene.options" :key="option.id" class="case-option">
                    <div class="flex min-w-0 flex-1 items-start gap-3"><input :id="`best-${scene.id}-${option.id}`" type="radio" :name="`best-${scene.id}`" :checked="option.quality === 'best'" class="mt-1 h-5 w-5 shrink-0" style="accent-color:var(--brand)" @change="chooseBest(scene, option)"><label :for="`best-${scene.id}-${option.id}`" class="min-w-0 flex-1 cursor-pointer"><span class="font-medium t-ink">{{ option.option_text }}</span><span class="mt-1 flex flex-wrap items-center gap-2 text-xs t-muted"><strong>{{ qualityLabel[option.quality] }}</strong><span>•</span><span>{{ option.feedback }}</span></span></label></div>
                    <div class="flex flex-wrap gap-2"><BaseButton size="sm" variant="ghost" :disabled="optionIndex === 0 || busy" :aria-label="`Pindahkan opsi ${optionIndex + 1} ke atas`" @click="reorderOption(scene, optionIndex, -1)">Naik</BaseButton><BaseButton size="sm" variant="ghost" :disabled="optionIndex === scene.options.length - 1 || busy" :aria-label="`Pindahkan opsi ${optionIndex + 1} ke bawah`" @click="reorderOption(scene, optionIndex, 1)">Turun</BaseButton><BaseButton size="sm" variant="secondary" @click="beginOption(scene, option)">Edit</BaseButton><BaseButton size="sm" variant="danger" :disabled="scene.options.length <= 2 || option.quality === 'best' || busy" :title="option.quality === 'best' ? 'Pilih Best response lain sebelum menghapus opsi ini.' : ''" @click="deleteOption(scene, option)">Hapus</BaseButton></div>
                </div>
            </fieldset>
            <div v-if="editingOption?.sceneId === scene.id" class="mt-4 grid gap-3 rounded-2xl p-4 sm:grid-cols-2" style="background:var(--surface-2)"><BaseInput :id="`option-${scene.id}-text`" v-model="optionForm.option_text" label="Teks opsi" class="sm:col-span-2" /><BaseSelect v-if="optionForm.quality !== 'best'" :id="`option-${scene.id}-quality`" v-model="optionForm.quality" label="Kualitas respons"><option value="acceptable">Acceptable</option><option value="poor">Poor</option></BaseSelect><p v-else class="self-center text-sm t-muted">Opsi ini adalah Best response. Gunakan pilihan radio di atas untuk memindahkan penanda secara atomik.</p><BaseTextarea :id="`option-${scene.id}-feedback`" v-model="optionForm.feedback" label="Feedback edukatif" class="sm:col-span-2" /><div class="flex flex-wrap justify-end gap-2 sm:col-span-2"><BaseButton variant="ghost" @click="cancelOption">Batal</BaseButton><BaseButton :loading="busy" @click="saveOption(scene)">Simpan opsi</BaseButton></div></div>
            <BaseButton v-else class="mt-4" size="sm" variant="secondary" :disabled="scene.options.length >= 4 || busy" @click="beginOption(scene)">Tambah opsi</BaseButton>
        </article>

        <div class="rounded-2xl border border-dashed p-4 sm:p-5" style="border-color:var(--line)"><h4 class="font-semibold t-ink">Tambah adegan</h4><div class="mt-3 space-y-4"><BaseTextarea id="new-case-scene" v-model="sceneForm.situation" label="Situasi" :error="sceneForm.errors.situation" /><fieldset class="space-y-3"><legend class="text-sm font-semibold t-ink">Opsi respons</legend><div v-for="(option, index) in sceneForm.options" :key="index" class="grid gap-3 rounded-2xl p-3 sm:grid-cols-[auto_1fr]" style="background:var(--surface-2)"><input :id="`new-best-${index}`" type="radio" name="new-best" :checked="option.quality === 'best'" class="mt-8 h-5 w-5" style="accent-color:var(--brand)" :aria-label="`Jadikan opsi ${index + 1} Best response`" @change="chooseDraftBest(index)"><div class="grid gap-3 sm:grid-cols-2"><BaseInput :id="`new-option-${index}`" v-model="option.option_text" :label="`Opsi ${index + 1}`" class="sm:col-span-2" /><BaseSelect v-if="option.quality !== 'best'" :id="`new-quality-${index}`" v-model="option.quality" label="Kualitas"><option value="acceptable">Acceptable</option><option value="poor">Poor</option></BaseSelect><p v-else class="self-center text-sm font-semibold t-ink">Best response</p><BaseTextarea :id="`new-feedback-${index}`" v-model="option.feedback" label="Feedback edukatif" class="sm:col-span-2" /><BaseButton variant="ghost" size="sm" :disabled="sceneForm.options.length <= 2" @click="removeDraftOption(index)">Hapus opsi</BaseButton></div></div></fieldset><div class="flex flex-wrap justify-between gap-3"><BaseButton variant="secondary" size="sm" :disabled="sceneForm.options.length >= 4" @click="addDraftOption">Tambah opsi</BaseButton><BaseButton :loading="busy" @click="createScene">Tambah adegan</BaseButton></div></div></div>

        <ConfirmationDialog :show="deletingScene !== null" title="Hapus adegan?" description="Adegan dan seluruh opsi responsnya akan dihapus dari draf Course. Tindakan ini tidak memengaruhi versi yang sudah diterbitkan." confirm-label="Hapus adegan" processing-label="Menghapus…" :processing="busy" destructive @cancel="deletingScene = null" @confirm="confirmDeleteScene" />
    </div>
</template>

<style scoped>
.case-scene{border:1px solid var(--line);border-radius:1rem;padding:1rem;background:var(--surface)}
.case-option{display:flex;min-height:44px;flex-direction:column;gap:.75rem;border:1px solid var(--line);border-radius:1rem;padding:.85rem;background:var(--surface-2)}
@media(min-width:768px){.case-scene{padding:1.25rem}.case-option{flex-direction:row;align-items:flex-start;justify-content:space-between}}
@media(prefers-reduced-motion:reduce){.case-scene,.case-option{transition:none}}
</style>
