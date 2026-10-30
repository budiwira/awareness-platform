<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';

const page = usePage();
const isMenuOpen = ref(false);
const menuButton = ref(null);
const theme = ref('light');
const isAuthenticated = computed(() => Boolean(page.props.auth?.user));
const primaryHref = computed(() => isAuthenticated.value ? '/dashboard' : '/login?view=signup');
const primaryLabel = computed(() => isAuthenticated.value ? 'Open Dashboard' : 'Get Started');
const accountHref = computed(() => isAuthenticated.value ? '/dashboard' : '/login');
const accountLabel = computed(() => isAuthenticated.value ? 'Dashboard' : 'Sign In');

const navigation = [
    ['Features', 'features'], ['How it works', 'how-it-works'], ['Pricing', 'plans'], ['Security', 'security'],
];
const capabilities = [
    ['LEARN', 'Structured learning', 'Courses, Programs, and Learning Paths', 'imgVector21.svg'],
    ['PRACTICE', 'CTF & security exercises', 'Challenges, Events, and Case Studies', 'imgVector13.svg'],
    ['RESPOND', 'Tabletop exercise', 'Current organizational readiness workflows', 'imgGriddyIconsPackageFilled.svg'],
    ['MEASURE', 'Progress & evidence', 'Certificates, history, reporting, and audit evidence', 'imgIconoirStatsUpSquareSolid.svg'],
];
const features = [
    ['Structured Learning', 'Course-based learning with Article, Video, Quiz, and Course-native Case Study experiences.'],
    ['Programs & Learning Paths', 'Organize learning through organizational Programs and ordered Learning Paths.'],
    ['CTF & Events', 'Hands-on security challenges and Events with authoritative server-side validation.'],
    ['Tabletop Exercise', 'Current collaborative readiness exercises for structured incident-response practice.'],
    ['Progress & Evidence', 'Track learner progress, Certificates, Learning History, reporting, and retained evidence.'],
    ['Multi-Tenant Administration', 'Platform Admin, Tenant Admin, and Learner workflows with tenant-scoped authorization.'],
];
const steps = [
    ['Assign', 'Tenant administrators organize learning and readiness activities.'],
    ['Learn & Practice', 'Learners complete Courses, assessments, Case Studies, and CTF activities.'],
    ['Respond', 'Teams participate in current Tabletop readiness exercises.'],
    ['Measure', 'Track progress, Certificates, Learning History, and reporting.'],
];
const security = [
    ['Multi-Tenant Isolation', 'Tenant data boundaries are enforced server-side.'],
    ['Role-Based Access Control', 'Platform Admin, Tenant Admin, and Learner authorization.'],
    ['PostgreSQL Row-Level Security', 'Database-level tenant protection for supported modern domains.'],
    ['Private Media Authorization', 'Protected access to private Course media such as Video.'],
    ['Auditability', 'Security-sensitive actions produce traceable evidence.'],
    ['Assessment & CTF Integrity', 'Server-authoritative Quiz behavior and secure CTF grading.'],
];
const plans = [
    ['Learning Foundation', 'Build a structured awareness program around current learning capabilities.', ['Courses and applied content', 'Programs and Learning Paths', 'Progress and learning evidence']],
    ['Practice & Readiness', 'Extend learning with hands-on practice and organizational readiness.', ['CTF challenges and Events', 'Security-oriented Case Studies', 'Current Tabletop Exercise']],
    ['Organization Governance', 'Coordinate access, reporting, and evidence across tenant-scoped workspaces.', ['Role-based administration', 'Reporting and Certificates', 'Audit-backed evidence']],
];

const closeMenu = () => { isMenuOpen.value = false; };
const scrollTo = (id) => {
    closeMenu();
    document.getElementById(id)?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
};
const toggleTheme = () => {
    theme.value = theme.value === 'light' ? 'dark' : 'light';
    document.documentElement.dataset.theme = theme.value;
    localStorage.setItem('theme', theme.value);
};
const onKeydown = (event) => {
    if (event.key !== 'Escape' || !isMenuOpen.value) return;
    closeMenu();
    requestAnimationFrame(() => menuButton.value?.focus());
};
onMounted(() => {
    theme.value = localStorage.getItem('theme') || 'light';
    document.documentElement.dataset.theme = theme.value;
    document.addEventListener('keydown', onKeydown);
});
onUnmounted(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Head title="Cybersecurity Awareness & Readiness Platform" />
    <div class="public-page fade-in">
        <header class="site-header">
            <nav class="nav-shell shell" aria-label="Primary navigation">
                <button class="brand" type="button" aria-label="SecurAware home" @click="scrollTo('home')"><ApplicationLogo class="brand-logo" /></button>
                <div class="desktop-nav"><a v-for="item in navigation" :key="item[1]" :href="`#${item[1]}`">{{ item[0] }}</a></div>
                <div class="nav-actions">
                    <button class="theme-button" type="button" :aria-label="`Switch to ${theme === 'light' ? 'dark' : 'light'} theme`" @click="toggleTheme"><img src="/images/securaware/auth-imgMaterialSymbolsLightDarkModeOutlineRounded.svg" alt="" width="24" height="24"></button>
                    <Link :href="accountHref" class="sign-in">{{ accountLabel }}</Link>
                    <button ref="menuButton" class="menu-button" type="button" :aria-expanded="isMenuOpen" aria-controls="mobile-navigation" aria-label="Toggle navigation" @click="isMenuOpen = !isMenuOpen"><span></span><span></span></button>
                </div>
                <div v-if="isMenuOpen" id="mobile-navigation" class="mobile-nav" role="navigation" aria-label="Mobile navigation"><a v-for="item in navigation" :key="item[1]" :href="`#${item[1]}`" @click="closeMenu">{{ item[0] }}</a><Link :href="accountHref" @click="closeMenu">{{ accountLabel }}</Link></div>
            </nav>
        </header>

        <main>
            <section id="home" class="hero section-anchor">
                <div class="hero-shell shell">
                    <div class="hero-copy">
                        <span class="eyebrow"><span aria-hidden="true">◆</span> Cybersecurity Awareness &amp; Readiness Platform</span>
                        <h1>Transforming Human Awareness into Incident-Ready Defense</h1>
                        <p>Build security awareness through structured learning, practical exercises, and organizational readiness—all within a secure multi-tenant platform.</p>
                        <div class="hero-actions"><Link :href="primaryHref" class="btn btn-primary">{{ primaryLabel }} <span aria-hidden="true">↗</span></Link><a class="btn btn-secondary" href="#capabilities">Explore Capabilities</a></div>
                        <ul class="hero-summary" aria-label="Platform capability summary"><li v-for="item in capabilities" :key="item[0]"><strong>{{ item[0] }}</strong><span>{{ item[1] }}</span></li></ul>
                    </div>
                    <div class="hero-media"><img src="/images/securaware/imgUnsplashAvSfPw5Tp68.png" alt="Professional reviewing cybersecurity information on a laptop" width="960" height="550"><div class="hero-proof" aria-hidden="true"><span>Secure delivery</span><strong>Tenant-aware</strong></div></div>
                </div>
            </section>

            <section id="capabilities" class="capabilities section-anchor">
                <div class="shell">
                    <header class="section-heading centered"><span class="section-kicker">What you can do</span><h2>Awareness and Readiness in One Platform</h2><p>Move from structured learning to practical decisions, coordinated response, and measurable evidence.</p></header>
                    <div class="capability-grid"><article v-for="item in capabilities" :key="item[0]"><span class="icon-tile"><img :src="`/images/securaware/${item[3]}`" alt="" width="28" height="28"></span><span class="capability-label">{{ item[0] }}</span><h3>{{ item[1] }}</h3><p>{{ item[2] }}</p></article></div>
                </div>
            </section>

            <section id="features" class="features section-anchor">
                <div class="feature-shell shell">
                    <header class="section-heading feature-intro"><span class="section-kicker">Features</span><h2>Key Features</h2><p>Deliver structured learning, practical readiness, and measurable evidence through one secure platform.</p><a class="text-link" href="#how-it-works">See how it works <span aria-hidden="true">→</span></a></header>
                    <ol class="feature-list"><li v-for="(item, index) in features" :key="item[0]"><span class="feature-number">{{ String(index + 1).padStart(2, '0') }}</span><div><h3>{{ item[0] }}</h3><p>{{ item[1] }}</p></div></li></ol>
                </div>
            </section>

            <section id="how-it-works" class="process section-anchor">
                <div class="shell"><header class="section-heading centered"><span class="section-kicker">Process</span><h2>How It Works</h2><p>Build awareness and readiness in four clear steps.</p></header><ol class="process-grid"><li v-for="(step, index) in steps" :key="step[0]"><span class="step-line" aria-hidden="true"></span><strong>{{ String(index + 1).padStart(2, '0') }}</strong><h3>{{ step[0] }}</h3><p>{{ step[1] }}</p></li></ol></div>
            </section>

            <section id="security" class="security section-anchor">
                <div class="security-shell shell">
                    <div class="security-intro"><span class="section-kicker">Trust</span><h2>Security by Design</h2><p>Verified controls protect access, tenant boundaries, content, and evidence.</p><div class="security-mark" aria-hidden="true"><span><span><img src="/images/securaware/auth-imgLockKeyhole.svg" alt="" width="38" height="38"></span></span></div></div>
                    <ul class="security-list"><li v-for="(item, index) in security" :key="item[0]"><span class="security-icon" aria-hidden="true">{{ String(index + 1).padStart(2, '0') }}</span><div><h3>{{ item[0] }}</h3><p>{{ item[1] }}</p></div></li></ul>
                </div>
            </section>

            <section id="plans" class="plans section-anchor">
                <div class="shell">
                    <header class="section-heading centered"><span class="section-kicker">Plans</span><h2>Choose the Right Capability Focus</h2><p>Choose the capability focus that best supports your organization's security awareness and readiness goals.</p></header>
                    <div class="plan-grid"><article v-for="(plan, index) in plans" :key="plan[0]" :class="{ featured: index === 1 }"><span class="plan-label">{{ index === 1 ? 'Readiness focus' : 'Capability focus' }}</span><h3>{{ plan[0] }}</h3><p>{{ plan[1] }}</p><ul><li v-for="entry in plan[2]" :key="entry"><span aria-hidden="true">✓</span>{{ entry }}</li></ul><Link :href="primaryHref" class="plan-action">{{ primaryLabel }}</Link></article></div>
                </div>
            </section>

            <section class="cta-section">
                <div class="final-cta shell"><span class="section-kicker">Build readiness</span><h2>Build a More Security-Ready Organization</h2><p>Connect structured learning, practical exercises, response readiness, and measurable evidence in one secure platform.</p><div class="cta-actions"><Link :href="primaryHref" class="btn cta-primary">{{ primaryLabel }}</Link><Link :href="accountHref" class="btn cta-secondary">{{ accountLabel }}</Link></div></div>
            </section>
        </main>

        <footer>
            <div class="footer-shell shell"><div class="footer-about"><div class="footer-brand"><ApplicationLogo class="footer-logo" /></div><p>Cybersecurity awareness and readiness through structured learning, practical exercises, current Tabletop workflows, and measurable evidence.</p><a href="mailto:ptisisi@sisi.co.id">ptisisi@sisi.co.id</a></div><nav aria-label="Product navigation"><strong>Product</strong><a href="#capabilities">Capabilities</a><a href="#features">Features</a><a href="#security">Security</a></nav><nav aria-label="Plan and access navigation"><strong>Access</strong><a href="#plans">Plans</a><Link :href="accountHref">{{ accountLabel }}</Link><Link :href="primaryHref">{{ primaryLabel }}</Link></nav></div>
            <div class="footer-bottom shell"><span>Security Awareness &amp; Incident Readiness Platform</span><span>© 2026 SecurAware</span></div>
        </footer>
    </div>
</template>

<style scoped>
.public-page{min-height:100vh;overflow:hidden;background:var(--public-bg);color:var(--public-text);font-family:Inter,system-ui,sans-serif}.shell{width:min(calc(100% - 48px),1264px);margin-inline:auto}.section-anchor{scroll-margin-top:86px}.site-header{position:sticky;top:0;z-index:100;background:color-mix(in srgb,var(--public-bg) 94%,transparent);border-bottom:1px solid var(--public-border);backdrop-filter:blur(18px)}.nav-shell{position:relative;min-height:78px;display:flex;align-items:center}.brand{min-height:44px;display:flex;align-items:center;gap:10px;padding:0;border:0;background:none;color:var(--public-text);font:700 17px/1 Inter,sans-serif;cursor:pointer}.brand img{width:34px;height:34px}.desktop-nav{position:absolute;left:50%;display:flex;align-items:center;gap:34px;transform:translateX(-50%)}.desktop-nav a{min-height:44px;display:flex;align-items:center;color:var(--public-text-muted);font-size:14px;font-weight:600;transition:color 180ms ease}.desktop-nav a:hover,.desktop-nav a:focus-visible{color:var(--public-brand)}.nav-actions{display:flex;align-items:center;gap:8px;margin-left:auto}.sign-in{min-width:118px;min-height:44px;display:flex;align-items:center;justify-content:center;border-radius:var(--r-full);background:var(--public-button-primary);color:var(--public-button-primary-text);font-size:14px;font-weight:700;transition:transform 180ms ease,background-color 180ms ease,box-shadow 180ms ease}.sign-in:hover,.sign-in:focus-visible{background:var(--public-brand-hover);box-shadow:var(--public-shadow);transform:translateY(-1px)}.sign-in:active{transform:translateY(0)}.theme-button,.menu-button{width:44px;height:44px;display:grid;place-items:center;border:0;border-radius:var(--r-lg);background:none;cursor:pointer;transition:background-color 180ms ease,transform 180ms ease}.theme-button:hover,.theme-button:focus-visible,.menu-button:hover,.menu-button:focus-visible{background:var(--public-brand-soft)}.theme-button:active,.menu-button:active{transform:scale(.96)}.theme-button img{width:24px;height:24px}.menu-button,.mobile-nav{display:none}
.hero{padding:34px 0 72px}.hero-shell{min-height:610px;display:grid;grid-template-columns:minmax(0,1.02fr) minmax(440px,.98fr);align-items:stretch;border:1px solid var(--public-border);border-radius:var(--r-2xl);overflow:hidden;background:var(--public-surface);box-shadow:var(--public-shadow)}.hero-copy{position:relative;z-index:2;padding:76px 30px 54px 62px}.eyebrow,.section-kicker{display:inline-flex;align-items:center;gap:8px;color:var(--public-brand-strong);font-size:12px;font-weight:800;letter-spacing:.1em;text-transform:uppercase}.eyebrow{padding:8px 12px;border-radius:var(--r-full);background:var(--public-brand-soft);letter-spacing:.035em;text-transform:none}.eyebrow span{font-size:9px}.hero h1,.section-heading h2,.security-intro h2,.final-cta h2{font-family:'DM Serif Display',serif;font-weight:400;letter-spacing:-.025em}.hero h1{max-width:640px;margin:24px 0 18px;font-size:clamp(48px,5.1vw,76px);line-height:1.01;color:var(--public-text)}.hero-copy>p{max-width:590px;margin:0;color:var(--public-text-muted);font-size:17px;line-height:1.65}.hero-actions,.cta-actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:30px}.btn{min-height:48px;display:inline-flex;align-items:center;justify-content:center;padding:0 22px;border:1px solid transparent;border-radius:var(--r-full);font-size:14px;font-weight:800;transition:transform 180ms ease,background-color 180ms ease,border-color 180ms ease,box-shadow 180ms ease}.btn:hover,.btn:focus-visible{transform:translateY(-2px)}.btn:active{transform:translateY(0)}.btn-primary{gap:10px;background:var(--public-button-primary);color:var(--public-button-primary-text)}.btn-primary:hover,.btn-primary:focus-visible{background:var(--public-brand-hover);box-shadow:var(--public-shadow)}.btn-secondary{border-color:var(--public-outline-button-border);color:var(--public-text);background:var(--public-bg)}.btn-secondary:hover,.btn-secondary:focus-visible{border-color:var(--public-brand);color:var(--public-brand-strong);background:var(--public-brand-soft)}.hero-summary{display:flex;flex-wrap:wrap;gap:10px 20px;margin:40px 0 0;padding:0;list-style:none}.hero-summary li{display:flex;align-items:center;gap:7px;color:var(--public-text-muted);font-size:11px}.hero-summary strong{color:var(--public-brand-strong);font-size:10px;letter-spacing:.08em}.hero-media{position:relative;min-height:610px;overflow:hidden}.hero-media:before{content:"";position:absolute;z-index:1;inset:0;background:linear-gradient(90deg,var(--public-surface),transparent 25%)}.hero-media img{width:100%;height:100%;object-fit:cover;opacity:.78}.hero-proof{position:absolute;z-index:2;right:28px;bottom:28px;min-width:164px;padding:14px 17px;border:1px solid color-mix(in srgb,#fff 55%,transparent);border-radius:var(--r-xl);background:color-mix(in srgb,var(--public-surface) 84%,transparent);box-shadow:var(--public-shadow);backdrop-filter:blur(12px)}.hero-proof span,.hero-proof strong{display:block}.hero-proof span{color:var(--public-text-muted);font-size:11px}.hero-proof strong{margin-top:4px;font-size:14px}
.capabilities{padding:96px 0 106px}.section-heading h2,.security-intro h2{margin:12px 0 0;color:var(--public-text);font-size:clamp(38px,4vw,54px);line-height:1.08}.section-heading>p,.security-intro>p{max-width:670px;margin:16px 0 0;color:var(--public-text-muted);font-size:15px;line-height:1.65}.centered{text-align:center}.centered>p{margin-inline:auto}.capability-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:20px;margin-top:56px}.capability-grid article{min-width:0;padding:26px 22px 8px;border-top:1px solid var(--public-border)}.icon-tile{width:50px;height:50px;display:grid;place-items:center;margin-bottom:22px;border-radius:var(--r-xl);background:var(--public-brand-soft)}.icon-tile img{width:28px;height:28px;object-fit:contain}.capability-label,.plan-label{color:var(--public-brand-strong);font-size:10px;font-weight:900;letter-spacing:.12em;text-transform:uppercase}.capability-grid h3{margin:8px 0 8px;color:var(--public-text);font-family:'DM Serif Display',serif;font-size:23px;font-weight:400}.capability-grid p{margin:0;color:var(--public-text-muted);font-size:13px;line-height:1.55}
.features{padding:102px 0;background:var(--public-brand-soft)}.feature-shell{display:grid;grid-template-columns:minmax(260px,.78fr) minmax(0,1.22fr);gap:92px}.feature-intro{align-self:start;position:sticky;top:116px}.text-link{min-height:44px;display:inline-flex;align-items:center;gap:8px;margin-top:25px;padding:0 16px;border:1px solid var(--public-outline-button-border);border-radius:var(--r-full);color:var(--public-text);font-size:12px;font-weight:800;transition:background-color 180ms ease,border-color 180ms ease}.text-link:hover,.text-link:focus-visible{border-color:var(--public-brand);background:var(--public-bg)}.feature-list{margin:0;padding:0;list-style:none}.feature-list li{display:grid;grid-template-columns:54px 1fr;gap:20px;padding:24px 0;border-bottom:1px solid color-mix(in srgb,var(--public-text) 13%,transparent)}.feature-list li:first-child{padding-top:0}.feature-number{padding-top:4px;color:var(--public-brand-strong);font-size:12px;font-weight:900}.feature-list h3,.process-grid h3,.security-list h3,.plan-grid h3{margin:0;color:var(--public-text);font-family:'DM Serif Display',serif;font-size:23px;font-weight:400}.feature-list p,.process-grid p,.security-list p{margin:7px 0 0;color:var(--public-text-muted);font-size:13px;line-height:1.55}
.process{padding:110px 0}.process-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:28px;margin:58px 0 0;padding:0;list-style:none}.process-grid li{min-width:0}.step-line{position:relative;display:block;height:1px;margin-bottom:20px;background:var(--public-border)}.step-line:before{content:"";position:absolute;left:0;top:-4px;width:9px;height:9px;border-radius:50%;background:var(--public-brand)}.process-grid strong{display:block;margin-bottom:18px;color:var(--public-brand);font-family:'DM Serif Display',serif;font-size:36px;font-weight:400}.process-grid h3{font-size:22px}
.security{padding:100px 0 112px;background:var(--public-section-bg)}.security-shell{display:grid;grid-template-columns:minmax(300px,.8fr) minmax(0,1.2fr);gap:88px;align-items:center}.security-mark{width:190px;height:190px;display:grid;place-items:center;margin-top:48px;border-radius:50%;background:color-mix(in srgb,var(--public-brand) 12%,transparent);box-shadow:inset 0 0 0 22px color-mix(in srgb,var(--public-brand) 10%,transparent)}.security-mark>span{width:112px;height:112px;display:grid;place-items:center;border-radius:50%;background:color-mix(in srgb,var(--public-brand) 22%,transparent)}.security-mark>span>span{width:66px;height:66px;display:grid;place-items:center;border-radius:50%;background:var(--public-button-primary);box-shadow:0 12px 35px color-mix(in srgb,var(--public-brand) 38%,transparent)}.security-mark img{filter:brightness(0) invert(1)}.security-list{margin:0;padding:0;list-style:none}.security-list li{display:grid;grid-template-columns:52px 1fr;gap:18px;padding:20px 0;border-bottom:1px solid var(--public-border)}.security-icon{width:40px;height:40px;display:grid;place-items:center;border-radius:var(--r-lg);background:var(--public-brand-soft);color:var(--public-brand-strong);font-size:11px;font-weight:900}.security-list h3{font-size:20px}
.plans{padding:104px 0 116px;background:color-mix(in srgb,var(--public-brand-soft) 76%,var(--public-section-bg))}.plan-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px;margin-top:54px}.plan-grid article{min-width:0;display:flex;flex-direction:column;padding:32px;border:1px solid var(--public-border);border-radius:var(--r-2xl);background:var(--public-surface-raised);box-shadow:0 16px 35px color-mix(in srgb,#000 8%,transparent)}.plan-grid article.featured{border-color:var(--public-brand);background:var(--public-button-primary);color:var(--public-button-primary-text);transform:translateY(-10px)}.plan-grid .featured .plan-label,.plan-grid .featured h3,.plan-grid .featured>p,.plan-grid .featured li{color:var(--public-button-primary-text)}.plan-grid h3{margin-top:12px;font-size:28px}.plan-grid article>p{min-height:72px;margin:13px 0 18px;color:var(--public-text-muted);font-size:13px;line-height:1.55}.plan-grid ul{display:grid;gap:13px;margin:0 0 30px;padding:20px 0 0;border-top:1px solid color-mix(in srgb,var(--public-text) 12%,transparent);list-style:none}.plan-grid li{display:flex;gap:10px;color:var(--public-text-muted);font-size:12px;line-height:1.45}.plan-grid li span{color:var(--public-brand-strong);font-weight:900}.plan-grid .featured li span{color:#fff}.plan-action{min-height:46px;display:flex;align-items:center;justify-content:center;margin-top:auto;border:1px solid var(--public-outline-button-border);border-radius:var(--r-full);color:var(--public-text);font-size:13px;font-weight:800;transition:transform 180ms ease,background-color 180ms ease}.plan-action:hover,.plan-action:focus-visible{transform:translateY(-2px);background:var(--public-brand-soft)}.featured .plan-action{border-color:#fff;background:#fff;color:var(--public-brand-strong)}.featured .plan-action:hover,.featured .plan-action:focus-visible{background:#eef4ff}
.cta-section{padding:94px 0;background:var(--public-bg)}.final-cta{position:relative;overflow:hidden;padding:78px 32px;border-radius:var(--r-2xl);text-align:center;background:linear-gradient(135deg,var(--public-brand),var(--public-brand-strong));color:#fff}.final-cta:before,.final-cta:after{content:"";position:absolute;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.09)}.final-cta:before{left:-90px;top:-120px}.final-cta:after{right:-60px;bottom:-150px}.final-cta>*{position:relative;z-index:1}.final-cta .section-kicker{color:#dce9ff}.final-cta h2{max-width:760px;margin:12px auto 0;color:#fff;font-size:clamp(38px,4.4vw,58px);line-height:1.05}.final-cta p{max-width:700px;margin:18px auto 0;color:#eaf2ff;font-size:15px;line-height:1.65}.cta-actions{justify-content:center}.cta-primary{background:#fff;color:var(--public-brand-strong)}.cta-primary:hover,.cta-primary:focus-visible{box-shadow:0 12px 30px rgba(0,0,0,.18)}.cta-secondary{border-color:rgba(255,255,255,.66);color:#fff}.cta-secondary:hover,.cta-secondary:focus-visible{background:rgba(255,255,255,.12)}
footer{padding:68px 0 26px;border-top:1px solid var(--public-border);background:var(--public-footer-bg)}.footer-shell{display:grid;grid-template-columns:minmax(280px,1.7fr) minmax(140px,.65fr) minmax(140px,.65fr);gap:72px}.footer-brand{display:flex;align-items:center;gap:9px;color:var(--public-text);font-size:17px}.footer-about>p{max-width:480px;margin:16px 0 14px;color:var(--public-text-muted);font-size:13px;line-height:1.65}.footer-about>a,.footer-shell nav a{min-height:44px;display:flex;align-items:center;color:var(--public-text-muted);font-size:13px;transition:color 180ms ease}.footer-about>a:hover,.footer-about>a:focus-visible,.footer-shell nav a:hover,.footer-shell nav a:focus-visible{color:var(--public-brand)}.footer-shell nav{display:flex;flex-direction:column}.footer-shell nav strong{margin-bottom:8px;color:var(--public-text);font-size:12px;letter-spacing:.08em;text-transform:uppercase}.footer-bottom{min-height:58px;display:flex;align-items:flex-end;justify-content:space-between;margin-top:40px;padding-top:20px;border-top:1px solid var(--public-border);color:var(--public-text-muted);font-size:11px}
.public-page :focus-visible{outline:2px solid var(--public-focus);outline-offset:3px}:global([data-theme="dark"] .theme-button img){filter:invert(1)}:global([data-theme="dark"] .hero-media img){opacity:.62}:global([data-theme="dark"] .hero-media:before){background:linear-gradient(90deg,var(--public-surface),transparent 28%)}
@media(min-width:981px){.hero{padding:24px 0 42px}.hero-copy{padding:52px 30px 38px 62px}.hero h1{margin:18px 0 14px}.hero-actions{margin-top:24px}.hero-summary{margin-top:28px}}
@media(max-width:980px){.desktop-nav{display:none}.menu-button{display:block;padding:10px}.menu-button span{display:block;width:20px;height:2px;margin:4px;background:var(--public-text)}.mobile-nav{position:absolute;top:70px;left:0;right:0;display:flex;flex-direction:column;padding:14px;border:1px solid var(--public-border);border-radius:0 0 var(--r-xl) var(--r-xl);background:var(--public-surface);box-shadow:var(--public-shadow)}.mobile-nav a{min-height:48px;display:flex;align-items:center;padding:0 12px;border-radius:var(--r-lg);color:var(--public-text);font-size:14px;font-weight:700}.mobile-nav a:hover,.mobile-nav a:focus-visible{background:var(--public-brand-soft);color:var(--public-brand-strong)}.nav-actions{margin-left:auto}.hero-shell{grid-template-columns:1fr}.hero-copy{padding:64px 48px 46px}.hero-media{min-height:430px}.hero-media:before{background:linear-gradient(180deg,var(--public-surface),transparent 23%)}.capability-grid{grid-template-columns:repeat(2,1fr)}.feature-shell,.security-shell{grid-template-columns:1fr;gap:52px}.feature-intro{position:static}.process-grid{grid-template-columns:repeat(2,1fr);gap:42px 28px}.plan-grid{grid-template-columns:1fr;max-width:660px;margin-inline:auto}.plan-grid article.featured{transform:none}.footer-shell{grid-template-columns:1.4fr .8fr .8fr;gap:36px}}
@media(max-width:640px){.shell{width:min(calc(100% - 32px),1264px)}.site-header .shell{width:calc(100% - 24px)}.nav-shell{min-height:70px}.sign-in{display:none}.hero{padding:16px 0 56px}.hero-shell{border-radius:var(--r-xl)}.hero-copy{padding:42px 24px 34px}.eyebrow{font-size:10px}.hero h1{margin-top:20px;font-size:clamp(42px,12vw,56px);line-height:1.02}.hero-copy>p{font-size:15px;line-height:1.6}.hero-actions{flex-direction:column}.hero-actions .btn{width:100%}.hero-summary{display:grid;grid-template-columns:1fr 1fr;gap:13px;margin-top:30px}.hero-summary li{display:block}.hero-summary span{display:block;margin-top:3px}.hero-media{min-height:320px}.hero-proof{right:18px;bottom:18px}.capabilities,.features,.process,.security,.plans{padding:76px 0}.section-heading h2,.security-intro h2{font-size:40px}.capability-grid{grid-template-columns:1fr;margin-top:38px}.capability-grid article{padding-inline:8px}.feature-list li{grid-template-columns:40px 1fr;gap:12px}.process-grid{grid-template-columns:1fr}.security-mark{width:160px;height:160px}.security-list li{grid-template-columns:44px 1fr;gap:12px}.plan-grid article{padding:26px}.cta-section{padding:70px 0}.final-cta{padding:62px 22px}.cta-actions{flex-direction:column}.cta-actions .btn{width:100%}.footer-shell{grid-template-columns:1fr;gap:30px}.footer-bottom{display:grid;gap:8px}.footer-shell nav a{min-height:44px}}
.eyebrow,.section-kicker,.feature-number,.security-icon,.hero-summary strong,.capability-label,.plan-label{color:var(--public-brand-on-soft)}
.feature-intro>p,.feature-list p{color:var(--public-text)}
.plans .section-heading>p{color:var(--public-text)}
@media(prefers-reduced-motion:reduce){.public-page *{scroll-behavior:auto!important;transition-duration:0s!important;animation-duration:0s!important}}
.brand{gap:0}.brand .brand-logo{display:block;width:188px;height:auto}.footer-brand{gap:0}.footer-logo{display:block;width:176px;height:auto}
</style>
