<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseInput from '@/Components/BaseInput.vue';
import BaseSelect from '@/Components/BaseSelect.vue';
import ConfirmationDialog from '@/Components/ConfirmationDialog.vue';

const props = defineProps({ modelValue: { type: String, default: '' }, uploadHandler: { type: Function, required: true }, disabled: Boolean });
const emit = defineEmits(['update:modelValue', 'upload-state', 'image-panel-state']);
const editor = ref(null);
const fileInput = ref(null);
const altInput = ref(null);
const imagePanel = ref(null);
const uploading = ref(false);
const selectedFigure = ref(null);
const removeImageOpen = ref(false);
const imagePanelOpen = ref(false);
const imageFile = ref(null);
const imageAlt = ref('');
const imageCaption = ref('');
const imageAlignment = ref('align-center');
const imageSize = ref('media-size-large');
const imageError = ref('');
const imagePreviewUrl = ref('');
let imageRange = null;
let editorRange = null;
let imageReturnFocus = null;
let imageObjectUrl = null;

const alignmentClasses = ['align-left', 'align-center', 'align-right', 'align-justify'];
const sizeClasses = ['media-size-small', 'media-size-medium', 'media-size-large', 'media-size-full'];
const calloutClasses = ['callout-info', 'callout-tip', 'callout-warning', 'callout-remember', 'callout-success', 'callout-danger'];

function sync() { emit('update:modelValue', editor.value?.innerHTML ?? ''); }
function captureSelection() {
    const selection = window.getSelection();
    if (selection?.rangeCount && editor.value?.contains(selection.anchorNode)) editorRange = selection.getRangeAt(0).cloneRange();
}
function restoreSelection() {
    if (!editorRange) return;
    const selection = window.getSelection();
    selection?.removeAllRanges();
    selection?.addRange(editorRange);
}
function command(name, value = null) {
    if (props.disabled) return;
    editor.value?.focus();
    restoreSelection();
    document.execCommand(name, false, value);
    sync();
    captureSelection();
}
function formatBlock(event) { command('formatBlock', event.target.value); event.target.value = ''; }
function currentBlock() {
    const anchor = editorRange?.startContainer;
    const node = anchor?.nodeType === Node.TEXT_NODE ? anchor.parentElement : anchor;
    const block = node?.closest?.('p,div,blockquote,h2,h3,h4,li,figure');
    return block && editor.value?.contains(block) ? block : null;
}
function applyClass(value, family) {
    if (!value || props.disabled) return;
    const block = currentBlock();
    if (!block) return;
    block.classList.remove(...family);
    const calloutFamily = family.includes('callout-info');
    if (calloutFamily) block.classList.remove('callout');
    if (value !== 'none') {
        block.classList.add(value);
        if (calloutFamily) block.classList.add('callout');
    }
    sync();
}
function addLink() {
    const value = window.prompt('Masukkan URL HTTPS:');
    if (!value) return;
    try {
        const parsed = new URL(value);
        if (parsed.protocol !== 'https:') throw new Error();
        command('createLink', parsed.href);
    } catch {
        emit('upload-state', { loading: false, error: 'Tautan harus menggunakan URL HTTPS yang valid.', success: '' });
    }
}
function saveSelection() {
    captureSelection();
    imageRange = editorRange?.cloneRange() ?? null;
}
function focusAlt() { nextTick(() => altInput.value?.$el?.querySelector('input')?.focus()); }
function openImagePicker() { saveSelection(); imageReturnFocus = document.activeElement; fileInput.value?.click(); }
function clearImagePreview() {
    if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
    imageObjectUrl = null;
    imagePreviewUrl.value = '';
}
async function prepareNewImage(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    imageFile.value = file;
    clearImagePreview();
    imageObjectUrl = URL.createObjectURL(file);
    imagePreviewUrl.value = imageObjectUrl;
    selectedFigure.value = null;
    imageAlt.value = '';
    imageCaption.value = '';
    imageAlignment.value = 'align-center';
    imageSize.value = 'media-size-large';
    imageError.value = '';
    imagePanelOpen.value = true;
    emit('image-panel-state', true);
    focusAlt();
}
async function editSelectedImage() {
    const figure = selectedFigure.value;
    const image = figure?.querySelector('img');
    if (!figure || !image) return;
    imageReturnFocus = document.activeElement;
    imageFile.value = null;
    clearImagePreview();
    imagePreviewUrl.value = image.getAttribute('src') ?? '';
    imageAlt.value = image.getAttribute('alt') ?? '';
    imageCaption.value = figure.querySelector('figcaption')?.textContent ?? '';
    imageAlignment.value = alignmentClasses.find((value) => figure.classList.contains(value)) ?? 'align-center';
    imageSize.value = sizeClasses.find((value) => image.classList.contains(value)) ?? 'media-size-large';
    imageError.value = '';
    imagePanelOpen.value = true;
    emit('image-panel-state', true);
    focusAlt();
}
function closeImagePanel() {
    if (uploading.value) return;
    imagePanelOpen.value = false;
    emit('image-panel-state', false);
    imageFile.value = null;
    clearImagePreview();
    imageError.value = '';
    nextTick(() => imageReturnFocus?.focus?.());
}
function trapImagePanel(event) {
    const controls = Array.from(imagePanel.value?.querySelectorAll('button:not([disabled]),input:not([disabled]),select:not([disabled])') ?? []).filter((element) => element.offsetParent !== null);
    const first = controls[0];
    const last = controls.at(-1);
    if (!first || !last) return;
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
}
function buildFigure(url) {
    const figure = document.createElement('figure');
    figure.className = imageAlignment.value;
    const image = document.createElement('img');
    image.src = url;
    image.alt = imageAlt.value.trim();
    image.className = imageSize.value;
    figure.appendChild(image);
    if (imageCaption.value.trim()) {
        const caption = document.createElement('figcaption');
        caption.textContent = imageCaption.value.trim();
        figure.appendChild(caption);
    }
    return figure;
}
function insertFigure(figure) {
    const block = imageRange?.startContainer?.nodeType === Node.TEXT_NODE
        ? imageRange.startContainer.parentElement?.closest('p,div,blockquote,h2,h3,h4,li,figure')
        : imageRange?.startContainer?.closest?.('p,div,blockquote,h2,h3,h4,li,figure');
    const paragraph = document.createElement('p');
    paragraph.appendChild(document.createElement('br'));
    if (block && editor.value?.contains(block)) block.after(figure, paragraph);
    else editor.value?.append(figure, paragraph);
    const range = document.createRange();
    range.selectNodeContents(paragraph);
    range.collapse(true);
    const selection = window.getSelection();
    selection?.removeAllRanges();
    selection?.addRange(range);
}
async function saveImage() {
    if (!imageAlt.value.trim()) { imageError.value = 'Teks alternatif wajib diisi.'; focusAlt(); return; }
    uploading.value = true;
    imageError.value = '';
    emit('upload-state', { loading: true, error: '', success: '' });
    try {
        if (selectedFigure.value) {
            const replacement = buildFigure(selectedFigure.value.querySelector('img')?.getAttribute('src') ?? '');
            selectedFigure.value.replaceWith(replacement);
            selectedFigure.value = replacement;
        } else {
            const url = await props.uploadHandler(imageFile.value);
            const figure = buildFigure(url);
            insertFigure(figure);
            selectedFigure.value = figure;
        }
        sync();
        imagePanelOpen.value = false;
        emit('image-panel-state', false);
        imageFile.value = null;
        clearImagePreview();
        imageRange = null;
        emit('upload-state', { loading: false, error: '', success: 'Gambar dan metadata berhasil disimpan.' });
        nextTick(() => imageReturnFocus?.focus?.());
    } catch (error) {
        imageError.value = error?.response?.data?.message ?? 'Gambar gagal disimpan.';
        emit('upload-state', { loading: false, error: imageError.value, success: '' });
    } finally {
        uploading.value = false;
    }
}
function selectImage(event) {
    const figure = event.target.closest?.('figure');
    selectedFigure.value = figure && editor.value?.contains(figure) ? figure : null;
}
function removeSelectedImage() {
    if (selectedFigure.value) removeImageOpen.value = true;
}
function confirmRemoveSelectedImage() {
    if (!selectedFigure.value) return;
    selectedFigure.value.remove();
    selectedFigure.value = null;
    removeImageOpen.value = false;
    sync();
    editor.value?.focus();
}
function pastePlain(event) { event.preventDefault(); document.execCommand('insertText', false, event.clipboardData?.getData('text/plain') ?? ''); }
onMounted(() => { if (editor.value) editor.value.innerHTML = props.modelValue; });
onBeforeUnmount(() => { clearImagePreview(); emit('image-panel-state', false); });
watch(() => props.modelValue, async (value) => { await nextTick(); if (editor.value && editor.value.innerHTML !== value) editor.value.innerHTML = value || ''; });
</script>

<template>
    <div class="course-editor" :class="{ 'is-disabled': disabled }">
        <div class="course-editor-toolbar" role="toolbar" aria-label="Format artikel" :inert="imagePanelOpen">
            <select class="editor-control" aria-label="Gaya paragraf" :disabled="disabled" @change="formatBlock"><option value="">Format</option><option value="p">Paragraf</option><option value="h2">Heading 2</option><option value="h3">Heading 3</option><option value="h4">Heading 4</option><option value="blockquote">Kutipan</option></select>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Bold" @click="command('bold')"><strong>B</strong></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Italic" @click="command('italic')"><em>I</em></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Underline" @click="command('underline')"><u>U</u></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Undo" @click="command('undo')">Urungkan</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Redo" @click="command('redo')">Ulangi</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="command('insertOrderedList')">Daftar angka</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="command('insertUnorderedList')">Daftar poin</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="addLink">Tautan</BaseButton>
            <select class="editor-control" aria-label="Perataan blok" :disabled="disabled" @change="applyClass($event.target.value, alignmentClasses); $event.target.value = ''"><option value="">Perataan</option><option value="align-left">Kiri</option><option value="align-center">Tengah</option><option value="align-right">Kanan</option><option value="align-justify">Rata kiri-kanan</option><option value="none">Default</option></select>
            <select class="editor-control" aria-label="Gaya callout" :disabled="disabled" @change="applyClass($event.target.value, calloutClasses); $event.target.value = ''"><option value="">Callout</option><option value="callout-info">Info</option><option value="callout-tip">Tip</option><option value="callout-warning">Peringatan</option><option value="callout-remember">Ingat</option><option value="none">Hapus callout</option></select>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="command('insertHorizontalRule')">Garis</BaseButton>
            <BaseButton size="sm" variant="secondary" :loading="uploading" :disabled="disabled" @click="openImagePicker">Tambah gambar</BaseButton>
            <BaseButton v-if="selectedFigure" size="sm" variant="secondary" :disabled="disabled" @click="editSelectedImage">Edit gambar</BaseButton>
            <BaseButton v-if="selectedFigure" size="sm" variant="danger" :disabled="disabled" @click="removeSelectedImage">Hapus gambar</BaseButton>
            <input ref="fileInput" class="sr-only" type="file" accept="image/jpeg,image/png,image/webp" aria-label="Pilih file gambar Article" :disabled="disabled" @change="prepareNewImage">
        </div>
        <div ref="editor" class="course-editor-body" :inert="imagePanelOpen" :contenteditable="!disabled" role="textbox" aria-multiline="true" aria-label="Konten artikel" @input="sync(); captureSelection()" @paste="pastePlain" @click="selectImage" @mouseup="captureSelection" @keyup="captureSelection" />

        <div v-if="imagePanelOpen" class="image-panel-backdrop" @keydown.esc.stop.prevent="closeImagePanel">
            <section ref="imagePanel" class="image-panel" role="dialog" aria-modal="true" aria-labelledby="image-panel-title" @keydown.tab="trapImagePanel">
                <div><h3 id="image-panel-title" class="font-display text-xl t-ink">{{ selectedFigure ? 'Edit gambar' : 'Tambahkan gambar' }}</h3><p class="mt-1 text-sm t-muted">Metadata ini tampil konsisten di Preview dan pengalaman learner.</p></div>
                <div class="image-preview mt-5"><p class="mb-2 text-xs font-semibold uppercase tracking-wide t-muted">Preview gambar</p><img :src="imagePreviewUrl" alt="" aria-hidden="true"></div>
                <div class="mt-5 grid gap-4 sm:grid-cols-2">
                    <BaseInput id="article-image-alt" ref="altInput" v-model="imageAlt" label="Teks alternatif" hint="Jelaskan informasi penting pada gambar." required class="sm:col-span-2" />
                    <BaseInput id="article-image-caption" v-model="imageCaption" label="Caption (opsional)" class="sm:col-span-2" />
                    <BaseSelect id="article-image-alignment" v-model="imageAlignment" label="Perataan"><option value="align-left">Kiri</option><option value="align-center">Tengah</option><option value="align-right">Kanan</option></BaseSelect>
                    <BaseSelect id="article-image-size" v-model="imageSize" label="Ukuran"><option value="media-size-small">Kecil</option><option value="media-size-medium">Sedang</option><option value="media-size-large">Besar</option><option value="media-size-full">Lebar penuh</option></BaseSelect>
                </div>
                <p v-if="imageError" class="mt-3 text-sm" style="color:var(--danger)" role="alert">{{ imageError }}</p>
                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end"><BaseButton variant="ghost" :disabled="uploading" @click="closeImagePanel">Batal</BaseButton><BaseButton :loading="uploading" @click="saveImage">{{ uploading ? 'Menyimpan…' : 'Simpan gambar' }}</BaseButton></div>
            </section>
        </div>
        <ConfirmationDialog
            :show="removeImageOpen"
            title="Hapus gambar dari artikel?"
            description="Gambar akan dihapus dari konten artikel yang sedang diedit. Simpan artikel untuk menerapkan perubahan ini."
            confirm-label="Hapus gambar"
            destructive
            @cancel="removeImageOpen = false"
            @confirm="confirmRemoveSelectedImage"
        />
    </div>
</template>

<style scoped>
.course-editor{position:relative;border:1px solid var(--input-border);border-radius:var(--r-card);background:var(--input-bg)}
.course-editor:focus-within{border-color:var(--brand);box-shadow:var(--glow)}
.course-editor-toolbar{position:sticky;top:0;z-index:10;display:flex;flex-wrap:wrap;gap:.25rem;padding:.625rem;border-bottom:1px solid var(--line);border-radius:var(--r-card) var(--r-card) 0 0;background:var(--surface-2)}
.course-editor-toolbar :deep(.base-btn--ghost){color:var(--ink)}
.editor-control{min-height:44px;border:1px solid var(--line);border-radius:.75rem;background:var(--surface);padding:0 .75rem;color:var(--ink);transition:border-color 175ms ease,box-shadow 175ms ease,transform 175ms ease}
.editor-control:hover{border-color:var(--brand)}.editor-control:active{transform:translateY(1px)}.editor-control:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.course-editor-body{min-height:520px;padding:clamp(1rem,3vw,2rem);color:var(--ink);line-height:1.75;outline:none}
.course-editor-body :deep(h2){font-size:1.75rem;font-weight:700}.course-editor-body :deep(h3){font-size:1.4rem;font-weight:700}.course-editor-body :deep(h4){font-size:1.15rem;font-weight:700}
.course-editor-body :deep(ol){list-style:decimal;padding-left:1.5rem}.course-editor-body :deep(ul){list-style:disc;padding-left:1.5rem}.course-editor-body :deep(blockquote){border-left:3px solid var(--brand);padding-left:1rem;color:var(--muted)}
.course-editor-body :deep(hr){margin:1.75rem 0;border:0;border-top:1px solid var(--line)}
.course-editor-body :deep(.align-left){text-align:left}.course-editor-body :deep(.align-center){text-align:center}.course-editor-body :deep(.align-right){text-align:right}.course-editor-body :deep(.align-justify){text-align:justify}
.course-editor-body :deep(figure){margin:1.5rem 0;border:2px solid transparent;border-radius:1rem;padding:.25rem}.course-editor-body :deep(figure:hover){border-color:var(--line)}
.course-editor-body :deep(img){display:inline-block;height:auto;max-width:100%;border-radius:1rem}.course-editor-body :deep(.media-size-small){width:min(100%,18rem)}.course-editor-body :deep(.media-size-medium){width:min(100%,32rem)}.course-editor-body :deep(.media-size-large){width:min(100%,48rem)}.course-editor-body :deep(.media-size-full){width:100%}
.course-editor-body :deep(figcaption){margin-top:.5rem;font-size:.875rem;color:var(--muted)}
.course-editor-body :deep(.callout){margin:1rem 0;border:1px solid var(--line);border-left:4px solid var(--brand);border-radius:1rem;padding:1rem}.course-editor-body :deep(.callout-info){background:var(--brand-soft)}.course-editor-body :deep(.callout-tip){background:var(--ok-bg)}.course-editor-body :deep(.callout-warning){background:var(--warn-bg)}.course-editor-body :deep(.callout-remember){background:var(--surface-2)}
.image-panel-backdrop{position:fixed;inset:0;z-index:70;display:grid;place-items:center;padding:1rem;background:var(--surface)}
.image-panel{width:min(100%,36rem);max-height:90vh;overflow-y:auto;border:1px solid var(--line);border-radius:1.5rem;background:var(--surface);padding:clamp(1.25rem,4vw,2rem);box-shadow:var(--shadow-lg)}
.image-preview{display:grid;place-items:center;border:1px solid var(--line);border-radius:1rem;background:var(--surface-2);padding:1rem}.image-preview p{justify-self:start}.image-preview img{max-height:16rem;max-width:100%;border-radius:.75rem;object-fit:contain}
.is-disabled{opacity:.78}.is-disabled .course-editor-body{cursor:not-allowed}
@media (max-width:390px){.course-editor-toolbar{flex-wrap:nowrap;overflow-x:auto}.course-editor-toolbar>*{flex:0 0 auto}.course-editor-body{min-height:420px}}
@media (prefers-reduced-motion:reduce){.editor-control{transition:none}}
</style>
