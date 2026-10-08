<script setup>
import { nextTick, onMounted, ref, watch } from 'vue';
import BaseButton from '@/Components/BaseButton.vue';

const props = defineProps({ modelValue: { type: String, default: '' }, uploadHandler: { type: Function, required: true }, disabled: Boolean });
const emit = defineEmits(['update:modelValue', 'upload-state']);
const editor = ref(null);
const fileInput = ref(null);
const uploading = ref(false);
let imageRange = null;

function sync() { emit('update:modelValue', editor.value?.innerHTML ?? ''); }
function command(name, value = null) { if (props.disabled) return; editor.value?.focus(); document.execCommand(name, false, value); sync(); }
function formatBlock(event) { command('formatBlock', event.target.value); event.target.value = ''; }
function applyCallout(value) {
    if (!value || props.disabled) return;
    const selection = window.getSelection();
    const node = selection?.anchorNode?.nodeType === Node.TEXT_NODE ? selection.anchorNode.parentElement : selection?.anchorNode;
    const block = node?.closest?.('p,div,blockquote,h2,h3,h4');
    if (block && editor.value?.contains(block)) { block.className = value; sync(); }
}
function addLink() {
    const value = window.prompt('Masukkan URL HTTPS:');
    if (!value) return;
    try { const parsed = new URL(value); if (parsed.protocol !== 'https:') throw new Error(); command('createLink', parsed.href); } catch { emit('upload-state', { error: 'Tautan harus menggunakan URL HTTPS yang valid.' }); }
}
function openImagePicker() {
    const selection = window.getSelection();
    if (selection?.rangeCount && editor.value?.contains(selection.anchorNode)) imageRange = selection.getRangeAt(0).cloneRange();
    fileInput.value?.click();
}
async function insertImage(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const alt = window.prompt('Teks alternatif gambar (wajib):')?.trim();
    if (!alt) { emit('upload-state', { error: 'Teks alternatif wajib diisi sebelum gambar ditambahkan.' }); return; }
    const caption = window.prompt('Caption gambar (opsional):')?.trim() ?? '';
    uploading.value = true; emit('upload-state', { loading: true, error: '' });
    try {
        const url = await props.uploadHandler(file);
        editor.value?.focus();
        if (imageRange) {
            const selection = window.getSelection();
            selection.removeAllRanges();
            selection.addRange(imageRange);
        }
        const escapedAlt = alt.replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[character]));
        const escapedCaption = caption.replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[character]));
        const markup = `<figure class="align-center"><img src="${url}" alt="${escapedAlt}" class="media-size-large">${caption ? `<figcaption>${escapedCaption}</figcaption>` : ''}</figure><p><br></p>`;
        document.execCommand('insertHTML', false, markup);
        sync(); emit('upload-state', { loading: false, success: 'Gambar berhasil ditambahkan.', error: '' });
    } catch (error) { emit('upload-state', { loading: false, error: error?.response?.data?.message ?? 'Upload gambar gagal.' }); }
    finally { uploading.value = false; imageRange = null; }
}
function pastePlain(event) { event.preventDefault(); document.execCommand('insertText', false, event.clipboardData?.getData('text/plain') ?? ''); }
onMounted(() => { if (editor.value) editor.value.innerHTML = props.modelValue; });
watch(() => props.modelValue, async (value) => { await nextTick(); if (editor.value && editor.value.innerHTML !== value) editor.value.innerHTML = value || ''; });
</script>

<template>
    <div class="course-editor" :class="{ 'is-disabled': disabled }">
        <div class="course-editor-toolbar" role="toolbar" aria-label="Format artikel">
            <select class="editor-control" aria-label="Gaya paragraf" :disabled="disabled" @change="formatBlock"><option value="">Format</option><option value="p">Paragraph</option><option value="h2">Heading 2</option><option value="h3">Heading 3</option><option value="h4">Heading 4</option><option value="blockquote">Blockquote</option></select>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Bold" @click="command('bold')"><strong>B</strong></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Italic" @click="command('italic')"><em>I</em></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" aria-label="Underline" @click="command('underline')"><u>U</u></BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="command('insertOrderedList')">Daftar angka</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="command('insertUnorderedList')">Daftar poin</BaseButton>
            <BaseButton size="sm" variant="ghost" :disabled="disabled" @click="addLink">Link</BaseButton>
            <select class="editor-control" aria-label="Gaya callout" :disabled="disabled" @change="applyCallout($event.target.value)"><option value="">Callout</option><option value="callout callout-info">Info</option><option value="callout callout-warning">Warning</option><option value="callout callout-success">Success</option><option value="callout callout-danger">Danger</option></select>
            <BaseButton size="sm" variant="secondary" :loading="uploading" :disabled="disabled" @click="openImagePicker">Tambah gambar</BaseButton>
            <input ref="fileInput" class="sr-only" type="file" accept="image/jpeg,image/png,image/webp" :disabled="disabled" @change="insertImage">
        </div>
        <div ref="editor" class="course-editor-body" :contenteditable="!disabled" role="textbox" aria-multiline="true" aria-label="Konten artikel" @input="sync" @paste="pastePlain" />
    </div>
</template>

<style scoped>
.course-editor{overflow:hidden;border:1px solid var(--input-border);border-radius:var(--r-card);background:var(--input-bg)}
.course-editor:focus-within{border-color:var(--brand);box-shadow:var(--glow)}
.course-editor-toolbar{display:flex;flex-wrap:wrap;gap:.25rem;padding:.5rem;border-bottom:1px solid var(--line);background:var(--surface-2)}
.editor-control{min-height:44px;border:1px solid var(--line);border-radius:.75rem;background:var(--surface);padding:0 .75rem;color:var(--ink)}
.editor-control:focus-visible{outline:2px solid var(--brand);outline-offset:2px}
.course-editor-body{min-height:280px;padding:1rem;color:var(--ink);line-height:1.7;outline:none}
.course-editor-body :deep(h2){font-size:1.5rem;font-weight:700}.course-editor-body :deep(h3){font-size:1.25rem;font-weight:700}.course-editor-body :deep(h4){font-size:1.1rem;font-weight:700}
.course-editor-body :deep(ol){list-style:decimal;padding-left:1.5rem}.course-editor-body :deep(ul){list-style:disc;padding-left:1.5rem}.course-editor-body :deep(blockquote){border-left:3px solid var(--brand);padding-left:1rem;color:var(--muted)}
.course-editor-body :deep(img){max-width:100%;border-radius:1rem}.course-editor-body :deep(figcaption){font-size:.875rem;color:var(--muted);text-align:center}
.course-editor-body :deep(.callout){margin:1rem 0;border:1px solid var(--line);border-radius:1rem;padding:1rem}.course-editor-body :deep(.callout-info){background:var(--brand-soft)}.course-editor-body :deep(.callout-warning){background:var(--warn-bg)}.course-editor-body :deep(.callout-success){background:var(--ok-bg)}.course-editor-body :deep(.callout-danger){background:var(--danger-bg)}
.is-disabled{opacity:.78}.is-disabled .course-editor-body{cursor:not-allowed}
@media (max-width:390px){.course-editor-toolbar>*{flex:1 1 auto}.course-editor-body{min-height:220px}}
</style>
