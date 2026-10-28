<script setup>
defineProps({ html: { type: String, default: '' } });
</script>

<template>
    <article class="course-article-content" v-html="html" />
</template>

<style scoped>
.course-article-content{width:min(100%,46rem);margin-inline:auto;color:var(--ink);font-size:1.025rem;line-height:1.8;overflow-wrap:anywhere}
.course-article-content :deep(h2),.course-article-content :deep(h3),.course-article-content :deep(h4){margin:2rem 0 .75rem;color:var(--ink);font-family:'Inter',sans-serif;font-weight:750;line-height:1.25;scroll-margin-top:5rem}
.course-article-content :deep(h2){font-size:clamp(1.55rem,4vw,2rem)}.course-article-content :deep(h3){font-size:clamp(1.3rem,3vw,1.55rem)}.course-article-content :deep(h4){font-size:1.15rem}
.course-article-content :deep(p),.course-article-content :deep(ul),.course-article-content :deep(ol),.course-article-content :deep(blockquote){margin:0 0 1.1rem}
.course-article-content :deep(ul),.course-article-content :deep(ol){padding-inline-start:1.6rem}.course-article-content :deep(ul){list-style:disc}.course-article-content :deep(ol){list-style:decimal}.course-article-content :deep(li+li){margin-top:.4rem}
.course-article-content :deep(blockquote){border-inline-start:.25rem solid var(--brand);border-radius:0 .75rem .75rem 0;background:var(--surface-2);padding:.75rem 1rem;color:var(--muted)}
.course-article-content :deep(a){color:var(--brand);font-weight:600;text-decoration:underline;text-decoration-thickness:.1em;text-underline-offset:.2em}.course-article-content :deep(a:hover){color:var(--brand-strong)}.course-article-content :deep(a:focus-visible){border-radius:.25rem;outline:2px solid var(--brand);outline-offset:3px}
.course-article-content :deep(hr){margin:2rem 0;border:0;border-top:1px solid var(--line)}
.course-article-content :deep(code){border:1px solid var(--line);border-radius:.35rem;padding:.08rem .35rem;background:var(--surface-2);font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:.9em}
.course-article-content :deep(pre){max-width:100%;overflow-x:auto;margin:1.5rem 0;border:1px solid var(--line);border-radius:1rem;padding:1rem;background:var(--surface-2);font-size:.9rem;line-height:1.65}.course-article-content :deep(pre code){border:0;padding:0;background:transparent}
.course-article-content :deep(table){display:block;width:100%;max-width:100%;overflow-x:auto;margin:1.5rem 0;border-collapse:collapse;border:1px solid var(--line);border-radius:.75rem}.course-article-content :deep(th),.course-article-content :deep(td){min-width:8rem;border-bottom:1px solid var(--line);padding:.7rem .8rem;text-align:left;vertical-align:top}.course-article-content :deep(th){background:var(--surface-2);font-size:.78rem;font-weight:800;letter-spacing:.04em}.course-article-content :deep(tr:last-child td){border-bottom:0}
.course-article-content :deep(.align-left){text-align:left}.course-article-content :deep(.align-center){text-align:center}.course-article-content :deep(.align-right){text-align:right}.course-article-content :deep(.align-justify){text-align:justify;hyphens:auto}
.course-article-content :deep(figure){margin:2rem 0}.course-article-content :deep(figure.align-left){text-align:left}.course-article-content :deep(figure.align-center){text-align:center}.course-article-content :deep(figure.align-right){text-align:right}
.course-article-content :deep(img){display:inline-block;height:auto;max-width:100%;border-radius:1rem;box-shadow:var(--shadow-sm)}.course-article-content :deep(.media-size-small){width:min(100%,18rem)}.course-article-content :deep(.media-size-medium){width:min(100%,32rem)}.course-article-content :deep(.media-size-large){width:min(100%,48rem)}.course-article-content :deep(.media-size-full){width:100%}
.course-article-content :deep(figcaption){margin-top:.65rem;color:var(--muted);font-size:.875rem;line-height:1.5}
.course-article-content :deep(.callout){position:relative;margin:1.5rem 0;border:1px solid var(--line);border-inline-start:4px solid var(--brand);border-radius:1rem;padding:2.5rem 1rem 1rem;background:var(--surface-2)}
.course-article-content :deep(.callout::before){position:absolute;top:.75rem;inset-inline-start:1rem;color:var(--ink);font-size:.75rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.course-article-content :deep(.callout-info){background:var(--brand-soft)}.course-article-content :deep(.callout-info::before){content:'Info'}
.course-article-content :deep(.callout-tip),.course-article-content :deep(.callout-success){background:var(--ok-bg)}.course-article-content :deep(.callout-tip::before){content:'Tip'}.course-article-content :deep(.callout-success::before){content:'Praktik baik'}
.course-article-content :deep(.callout-warning),.course-article-content :deep(.callout-danger){background:var(--warn-bg)}.course-article-content :deep(.callout-warning::before){content:'Peringatan'}.course-article-content :deep(.callout-danger::before){content:'Penting'}
.course-article-content :deep(.callout-remember::before){content:'Ingat'}
@media (max-width:390px){.course-article-content{font-size:.975rem;line-height:1.72}.course-article-content :deep(figure){margin:1.5rem 0}.course-article-content :deep(table){font-size:.9rem}}
@media (prefers-reduced-motion:reduce){.course-article-content :deep(*){scroll-behavior:auto!important}}
</style>

