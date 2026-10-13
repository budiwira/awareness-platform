<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import GamificationStats from './Partials/GamificationStats.vue';
import UpdateAvatarForm from './Partials/UpdateAvatarForm.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import { Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps({ mustVerifyEmail: Boolean, status: String, loginStreak: { type: Number, default: 0 }, earnedBadges: { type: Number, default: 0 } });
const page = usePage();
const user = computed(() => page.props.auth?.user);
const roleLabel = computed(() => ({ super_admin: 'Platform Admin', tenant_admin: 'Tenant Admin', user: 'Learner' }[user.value?.role] ?? user.value?.role_label ?? 'Pengguna'));
</script>

<template>
    <Head title="Profil" />
    <AppLayout title="Profil">
        <div class="profile-page fade-in">
            <section class="profile-hero" aria-labelledby="profile-title">
                <div><p class="profile-eyebrow">Akun &amp; keamanan</p><h1 id="profile-title" class="font-display">Profil</h1><p>Kelola identitas, preferensi, dan keamanan akun SecurAware Anda.</p></div>
                <span class="role-badge">{{ roleLabel }}</span>
            </section>
            <div class="profile-grid">
                <div class="profile-column"><div class="profile-card"><UpdateAvatarForm /></div><div class="profile-card"><UpdateProfileInformationForm :must-verify-email="mustVerifyEmail" :status="status" /></div><div class="profile-card"><GamificationStats :login-streak="loginStreak" :earned-badges="earnedBadges" /></div></div>
                <div class="profile-column"><div class="profile-card"><UpdatePasswordForm /></div><div class="profile-card profile-card--danger"><DeleteUserForm /></div></div>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.profile-page{max-width:1180px;margin:0 auto;padding:28px 20px 56px}.profile-hero{display:flex;align-items:flex-end;justify-content:space-between;gap:24px;padding:28px;border:1px solid var(--line);border-radius:var(--r-card);background:linear-gradient(135deg,var(--surface),var(--surface-2));box-shadow:var(--shadow-sm)}.profile-eyebrow{margin:0 0 8px;color:var(--brand);font-size:.72rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase}.profile-hero h1{margin:0;color:var(--ink);font-size:clamp(1.75rem,4vw,2.35rem);line-height:1.15}.profile-hero p:not(.profile-eyebrow){margin:10px 0 0;color:var(--muted);font-size:.95rem}.role-badge{flex:none;padding:8px 13px;border:1px solid var(--line);border-radius:999px;color:var(--ink);background:var(--surface);font-size:.78rem;font-weight:600}.profile-grid{display:grid;grid-template-columns:minmax(0,1.08fr) minmax(320px,.92fr);gap:24px;margin-top:24px}.profile-column{min-width:0;display:flex;flex-direction:column;gap:24px}.profile-card{padding:clamp(22px,3vw,32px);border:1px solid var(--line);border-radius:var(--r-card);background:var(--surface);box-shadow:var(--shadow-sm)}.profile-card--danger{border-color:color-mix(in srgb,var(--danger) 38%,var(--line))}@media(max-width:900px){.profile-grid{grid-template-columns:1fr}}@media(max-width:520px){.profile-page{padding:18px 12px 40px}.profile-hero{align-items:flex-start;flex-direction:column;padding:22px}.profile-card{padding:22px 18px}}
</style>
