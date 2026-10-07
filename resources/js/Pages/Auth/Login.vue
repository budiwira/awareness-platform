<script setup>
import { nextTick, onMounted, ref } from 'vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({
    canResetPassword: { type: Boolean, default: false },
    status: { type: String, default: null },
    initialView: { type: String, default: 'signin' },
});

const activeView = ref(props.initialView === 'signup' ? 'signup' : 'signin');
const showSignInPassword = ref(false);
const showSignUpPassword = ref(false);
const theme = ref('dark');
const signInForm = useForm({ email: '', password: '', remember: false });
const signUpForm = useForm({ name: '', email: '', password: '', password_confirmation: '' });

const selectView = (view) => {
    activeView.value = view;
    const url = new URL(window.location.href);
    if (view === 'signup') url.searchParams.set('view', 'signup');
    else url.searchParams.delete('view');
    window.history.replaceState({}, '', `${url.pathname}${url.search}`);
    nextTick(() => document.getElementById(`${view}-tab`)?.focus());
};

const submitSignIn = () => {
    signInForm.post(route('login'), {
        onFinish: () => signInForm.reset('password'),
    });
};

const submitSignUp = () => {
    signUpForm.post(route('register'), {
        preserveScroll: true,
        onFinish: () => signUpForm.reset('password', 'password_confirmation'),
    });
};

const toggleTheme = () => {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
};

onMounted(() => {
    theme.value = localStorage.getItem('theme') || 'dark';
    document.documentElement.dataset.theme = theme.value;
    if (props.initialView === 'signup' || new URLSearchParams(window.location.search).get('view') === 'signup') activeView.value = 'signup';
});
</script>

<template>
    <Head :title="activeView === 'signin' ? 'Sign In' : 'Start Your Free Trial'" />
    <main class="auth-page fade-in">
        <section class="auth-story" aria-labelledby="auth-story-title">
            <Link href="/" class="brand" aria-label="SecurAware home">
                <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 28 28" fill="none"><path d="M14 2.5 24 6.4v6.8c0 6.1-4.1 10.5-10 12.3-5.9-1.8-10-6.2-10-12.3V6.4L14 2.5Z"/><path d="m9.3 14 3.1 3.1 6.6-7"/></svg></span>
                <span>Secur<span>Aware</span></span>
            </Link>

            <div class="story-content">
                <p class="eyebrow"><span></span> Awareness into readiness</p>
                <h1 id="auth-story-title" class="font-display">Human readiness is your strongest <em>line of defense.</em></h1>
                <p>Bring adaptive learning, real-world simulations, and measurable readiness together in one secure workspace.</p>
                <div class="story-metrics" aria-label="Platform capability summary">
                    <div><strong>01</strong><span>Learn</span></div>
                    <i aria-hidden="true"></i>
                    <div><strong>02</strong><span>Simulate</span></div>
                    <i aria-hidden="true"></i>
                    <div><strong>03</strong><span>Respond</span></div>
                </div>
            </div>

            <p class="story-footer"><svg viewBox="0 0 20 20" fill="none"><path d="M10 2.5 17 5v4.8c0 4.3-2.9 7.4-7 8.7-4.1-1.3-7-4.4-7-8.7V5l7-2.5Z"/><path d="m7.1 10.2 1.8 1.8 4-4.2"/></svg> Secure access to your organization workspace</p>
        </section>

        <section class="auth-panel" aria-label="Authentication">
            <div class="panel-actions">
                <Link href="/" class="back-link"><svg viewBox="0 0 20 20" fill="none"><path d="m12.5 4.5-5.5 5.5 5.5 5.5"/></svg>Back to home</Link>
                <button type="button" class="theme-button" :aria-label="`Switch to ${theme === 'dark' ? 'light' : 'dark'} theme`" @click="toggleTheme">
                    <svg v-if="theme === 'dark'" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg>
                    <svg v-else viewBox="0 0 24 24" fill="none"><path d="M20.5 15.6A8.5 8.5 0 0 1 8.4 3.5 8.5 8.5 0 1 0 20.5 15.6Z"/></svg>
                </button>
            </div>

            <div class="auth-card">
                <Link href="/" class="mobile-brand" aria-label="SecurAware home"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 28 28" fill="none"><path d="M14 2.5 24 6.4v6.8c0 6.1-4.1 10.5-10 12.3-5.9-1.8-10-6.2-10-12.3V6.4L14 2.5Z"/><path d="m9.3 14 3.1 3.1 6.6-7"/></svg></span><span>Secur<span>Aware</span></span></Link>

                <div class="auth-selector" role="tablist" aria-label="Authentication option">
                    <button id="signin-tab" type="button" role="tab" :aria-selected="activeView === 'signin'" aria-controls="signin-panel" :tabindex="activeView === 'signin' ? 0 : -1" :class="{ active: activeView === 'signin' }" @click="selectView('signin')" @keydown.right.prevent="selectView('signup')">Sign In</button>
                    <button id="signup-tab" type="button" role="tab" :aria-selected="activeView === 'signup'" aria-controls="signup-panel" :tabindex="activeView === 'signup' ? 0 : -1" :class="{ active: activeView === 'signup' }" @click="selectView('signup')" @keydown.left.prevent="selectView('signin')">Sign Up</button>
                </div>

                <div v-if="activeView === 'signin'" id="signin-panel" role="tabpanel" aria-labelledby="signin-tab">
                    <div class="form-heading"><p class="form-kicker">Welcome back</p><h2 class="font-display">Welcome back to SecurAware</h2><p>Sign in to continue to your security awareness and readiness workspace.</p></div>
                    <div v-if="status" class="status-message" role="status">{{ status }}</div>
                    <form class="auth-form" @submit.prevent="submitSignIn">
                        <div class="field-group"><label for="email">Work Email</label><input id="email" v-model="signInForm.email" type="email" name="email" required autofocus autocomplete="username" placeholder="name@company.com" :aria-describedby="signInForm.errors.email ? 'email-error' : undefined"><InputError id="email-error" class="field-error" :message="signInForm.errors.email" /></div>
                        <div class="field-group"><div class="label-row"><label for="password">Password</label><Link v-if="canResetPassword" :href="route('password.request')">Forgot password?</Link></div><div class="password-field"><input id="password" v-model="signInForm.password" :type="showSignInPassword ? 'text' : 'password'" name="password" required autocomplete="current-password" placeholder="Enter your password" :aria-describedby="signInForm.errors.password ? 'password-error' : undefined"><button type="button" :aria-label="showSignInPassword ? 'Hide password' : 'Show password'" @click="showSignInPassword = !showSignInPassword"><svg v-if="!showSignInPassword" viewBox="0 0 24 24" fill="none"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg><svg v-else viewBox="0 0 24 24" fill="none"><path d="m3 3 18 18M10.6 6.1A10.6 10.6 0 0 1 12 6c6 0 9.5 6 9.5 6a16 16 0 0 1-2.2 3M6.4 6.4C3.9 8.1 2.5 12 2.5 12s3.5 6 9.5 6c1.5 0 2.8-.4 4-1"/></svg></button></div><InputError id="password-error" class="field-error" :message="signInForm.errors.password" /></div>
                        <label class="remember-row"><Checkbox id="remember" v-model:checked="signInForm.remember" /><span>Remember me</span></label>
                        <button type="submit" class="submit-button" :disabled="signInForm.processing"><span>{{ signInForm.processing ? 'Signing in…' : 'Sign In' }}</span><svg v-if="!signInForm.processing" viewBox="0 0 20 20" fill="none"><path d="M4 10h12m-5-5 5 5-5 5"/></svg><span v-else class="spinner" aria-hidden="true"></span></button>
                    </form>
                </div>

                <div v-else id="signup-panel" role="tabpanel" aria-labelledby="signup-tab">
                    <div class="form-heading"><p class="form-kicker">Free trial workspace</p><h2 class="font-display">Start your free trial</h2><p>Create your SecurAware account and explore the platform with your free trial workspace.</p></div>
                    <form class="auth-form" @submit.prevent="submitSignUp">
                        <div class="field-group"><label for="signup-name">Full Name</label><input id="signup-name" v-model="signUpForm.name" type="text" name="name" required autocomplete="name" placeholder="Your full name" :aria-describedby="signUpForm.errors.name ? 'signup-name-error' : undefined"><InputError id="signup-name-error" class="field-error" :message="signUpForm.errors.name" /></div>
                        <div class="field-group"><label for="signup-email">Work Email</label><input id="signup-email" v-model="signUpForm.email" type="email" name="email" required autocomplete="email" placeholder="name@company.com" :aria-describedby="signUpForm.errors.email ? 'signup-email-error' : undefined"><InputError id="signup-email-error" class="field-error" :message="signUpForm.errors.email" /></div>
                        <div class="field-group"><label for="signup-password">Password</label><div class="password-field"><input id="signup-password" v-model="signUpForm.password" :type="showSignUpPassword ? 'text' : 'password'" name="password" required autocomplete="new-password" placeholder="Create a strong password" :aria-describedby="signUpForm.errors.password ? 'signup-password-error' : undefined"><button type="button" :aria-label="showSignUpPassword ? 'Hide password' : 'Show password'" @click="showSignUpPassword = !showSignUpPassword"><svg viewBox="0 0 24 24" fill="none"><path d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg></button></div><InputError id="signup-password-error" class="field-error" :message="signUpForm.errors.password" /></div>
                        <div class="field-group"><label for="signup-password-confirmation">Confirm Password</label><input id="signup-password-confirmation" v-model="signUpForm.password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password" placeholder="Repeat your password"></div>
                        <button type="submit" class="submit-button" :disabled="signUpForm.processing"><span>{{ signUpForm.processing ? 'Creating your workspaceâ€¦' : 'Create Account & Start Free Trial' }}</span><svg v-if="!signUpForm.processing" viewBox="0 0 20 20" fill="none"><path d="M4 10h12m-5-5 5 5-5 5"/></svg><span v-else class="spinner" aria-hidden="true"></span></button>
                        <p class="supporting-copy"><svg viewBox="0 0 20 20" fill="none"><path d="M10 2.5 17 5v4.8c0 4.3-2.9 7.4-7 8.7-4.1-1.3-7-4.4-7-8.7V5l7-2.5Z"/><path d="m7.1 10.2 1.8 1.8 4-4.2"/></svg>No credit card required.</p>
                    </form>
                </div>
            </div>
        </section>
    </main>
</template>

<style scoped>
.auth-page{--auth-accent:var(--brand-mid);--auth-accent-strong:var(--brand);min-height:100vh;display:grid;grid-template-columns:minmax(430px,.9fr) minmax(560px,1.1fr);background:var(--bg)}.auth-story{position:relative;overflow:hidden;display:flex;min-height:100vh;flex-direction:column;justify-content:space-between;padding:44px clamp(38px,5vw,78px);color:var(--white);background:linear-gradient(150deg,var(--brand-dark-1),var(--brand-dark-2))}.auth-story:before{content:"";position:absolute;width:650px;height:650px;right:-44%;top:11%;border:1px solid var(--line);border-radius:50%;box-shadow:0 0 0 75px color-mix(in srgb,var(--brand) 5%,transparent),0 0 0 150px color-mix(in srgb,var(--brand) 4%,transparent)}.auth-story:after{content:"";position:absolute;inset:0;background:radial-gradient(circle at 80% 48%,color-mix(in srgb,var(--brand-mid) 25%,transparent),transparent 43%);pointer-events:none}.brand,.mobile-brand{position:relative;z-index:2;display:inline-flex;align-items:center;gap:11px;min-height:44px;color:var(--white);font-size:20px;font-weight:800;letter-spacing:-.04em}.brand>span:last-child>span,.mobile-brand>span:last-child>span{color:var(--auth-accent)}.brand-mark{display:grid;place-items:center;width:38px;height:38px;border-radius:11px;color:var(--white);background:linear-gradient(145deg,var(--auth-accent),var(--auth-accent-strong));box-shadow:0 9px 28px color-mix(in srgb,var(--brand) 35%,transparent)}.brand-mark svg{width:24px;height:24px;stroke:currentColor;stroke-width:1.8}.story-content{position:relative;z-index:2;max-width:630px}.eyebrow{display:flex;align-items:center;gap:9px;margin:0 0 21px;color:var(--on-hero-muted);font-size:11px;font-weight:800;letter-spacing:.13em;text-transform:uppercase}.eyebrow span{width:22px;height:2px;background:currentColor}.story-content h1{margin:0;color:var(--white);font-size:clamp(3.1rem,5vw,5.4rem);line-height:.98;letter-spacing:-.07em}.story-content h1 em{color:var(--auth-accent);font-style:normal}.story-content>p:last-of-type{max-width:570px;margin:27px 0 0;color:var(--on-hero-muted);font-size:16px;line-height:1.7}.story-metrics{display:grid;grid-template-columns:auto 1fr auto 1fr auto;align-items:center;gap:18px;margin-top:58px}.story-metrics div{display:flex;flex-direction:column;gap:6px}.story-metrics strong{color:var(--auth-accent);font-size:11px;letter-spacing:.12em}.story-metrics span{font-size:13px;font-weight:700}.story-metrics i{height:1px;background:var(--line)}.story-footer{position:relative;z-index:2;display:flex;align-items:center;gap:9px;margin:0;color:var(--on-hero-muted);font-size:12px}.story-footer svg{width:18px;height:18px;stroke:var(--ok);stroke-width:1.7}.auth-panel{position:relative;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:85px 45px 55px}.panel-actions{position:absolute;top:28px;left:32px;right:32px;display:flex;align-items:center;justify-content:space-between}.back-link{display:flex;align-items:center;gap:6px;min-height:44px;color:var(--muted);font-size:13px;font-weight:700;transition:color .18s ease}.back-link:hover,.back-link:focus-visible{color:var(--ink)}.back-link svg{width:18px;height:18px;stroke:currentColor;stroke-width:1.8}.theme-button{display:grid;place-items:center;width:44px;height:44px;border:0;border-radius:12px;color:var(--muted);background:transparent;transition:color .18s ease,background .18s ease,transform .18s ease}.theme-button:hover,.theme-button:focus-visible{color:var(--ink);background:var(--surface-2)}.theme-button:active{transform:scale(.96)}.theme-button svg{width:20px;height:20px;stroke:currentColor;stroke-width:1.8;stroke-linecap:round}.auth-card{width:min(100%,490px)}.mobile-brand{display:none;color:var(--ink);justify-content:center;margin-bottom:30px}.auth-selector{display:grid;grid-template-columns:1fr 1fr;margin-bottom:38px;padding:5px;border:1px solid var(--line);border-radius:15px;background:var(--surface-2)}.auth-selector button{min-height:46px;border:0;border-radius:10px;color:var(--muted);background:transparent;font-size:14px;font-weight:800;transition:color .18s ease,background .18s ease,box-shadow .18s ease,transform .18s ease}.auth-selector button:hover,.auth-selector button:focus-visible{color:var(--ink)}.auth-selector button:active{transform:scale(.99)}.auth-selector button.active{color:var(--ink);background:var(--surface);box-shadow:0 6px 20px rgba(0,0,0,.12)}.form-heading{margin-bottom:29px}.form-kicker{margin:0 0 10px;color:var(--auth-accent);font-size:11px;font-weight:800;letter-spacing:.13em;text-transform:uppercase}.form-heading h2{margin:0;font-size:clamp(2rem,3.2vw,2.75rem);line-height:1.06;letter-spacing:-.055em}.form-heading>p:last-child{margin:13px 0 0;color:var(--muted);font-size:14px;line-height:1.65}.status-message,.signup-notice{margin:0 0 20px;padding:13px 15px;border:1px solid var(--line);border-radius:12px;color:var(--ink);background:var(--brand-soft);font-size:12px;line-height:1.55}.auth-form{display:flex;flex-direction:column;gap:19px}.field-group label,.label-row label{display:block;margin-bottom:8px;color:var(--ink);font-size:12px;font-weight:800}.label-row{display:flex;align-items:center;justify-content:space-between}.label-row a{min-height:30px;color:var(--auth-accent);font-size:12px;font-weight:700;transition:color .18s ease}.label-row a:hover,.label-row a:focus-visible{color:var(--auth-accent-strong)}.field-group input{width:100%;min-height:49px;padding:0 14px;border:1px solid var(--line);border-radius:12px;color:var(--ink);background:var(--input-bg);font-size:14px;transition:border-color .18s ease,box-shadow .18s ease,background .18s ease}.field-group input::placeholder{color:var(--muted);opacity:.75}.field-group input:hover{border-color:color-mix(in srgb,var(--auth-accent) 50%,var(--line))}.field-group input:focus{outline:none;border-color:var(--auth-accent);box-shadow:0 0 0 3px var(--brand-soft)}.password-field{position:relative}.password-field input{padding-right:52px}.password-field button{position:absolute;top:2px;right:3px;display:grid;place-items:center;width:44px;height:44px;border:0;border-radius:10px;color:var(--muted);background:transparent;transition:color .18s ease,background .18s ease}.password-field button:hover,.password-field button:focus-visible{color:var(--ink);background:var(--surface-2)}.password-field svg{width:19px;height:19px;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}.field-error{margin-top:7px}.remember-row{display:flex;align-items:center;gap:10px;min-height:44px;width:max-content;color:var(--muted);font-size:13px;cursor:pointer}.submit-button{display:flex;align-items:center;justify-content:center;gap:12px;min-height:51px;margin-top:2px;padding:0 20px;border:0;border-radius:12px;color:var(--white);background:linear-gradient(135deg,var(--auth-accent-strong),var(--auth-accent));font-size:14px;font-weight:800;box-shadow:0 12px 28px color-mix(in srgb,var(--brand) 22%,transparent);transition:transform .18s ease,box-shadow .18s ease,filter .18s ease}.submit-button:hover,.submit-button:focus-visible{filter:brightness(1.06);box-shadow:0 16px 34px color-mix(in srgb,var(--brand) 32%,transparent);transform:translateY(-1px)}.submit-button:active{transform:translateY(1px)}.submit-button:disabled{cursor:not-allowed;filter:saturate(.55);opacity:.7;transform:none}.submit-button svg{width:19px;height:19px;stroke:currentColor;stroke-width:1.8}.spinner{width:17px;height:17px;border:2px solid color-mix(in srgb,var(--white) 35%,transparent);border-top-color:var(--white);border-radius:50%;animation:spin .7s linear infinite}.supporting-copy{display:flex;align-items:center;justify-content:center;gap:7px;margin:-3px 0 0;color:var(--muted);font-size:12px}.supporting-copy svg{width:17px;height:17px;stroke:var(--ok);stroke-width:1.7}.signup-notice{margin:0;border-color:color-mix(in srgb,var(--warn) 45%,var(--line));background:var(--warn-bg)}@keyframes spin{to{transform:rotate(360deg)}}
@media(max-width:980px){.auth-page{grid-template-columns:1fr}.auth-story{display:none}.auth-panel{padding:92px 30px 50px}.mobile-brand{display:flex}.auth-card{width:min(100%,520px)}}
@media(max-width:560px){.auth-panel{align-items:flex-start;padding:82px 20px 36px}.panel-actions{top:18px;left:18px;right:18px}.auth-card{padding-top:10px}.auth-selector{margin-bottom:30px}.form-heading h2{font-size:2rem}.auth-form{gap:17px}.mobile-brand{margin-bottom:24px}}
.auth-page{--auth-accent:var(--brand-contrast)}
.submit-button{background:linear-gradient(135deg,var(--brand-strong),var(--brand))}
@media(prefers-reduced-motion:reduce){.spinner{animation:none}.submit-button:hover{transform:none}}
</style>
