<svg class="route-map" viewBox="0 0 600 355" role="img" aria-labelledby="map-title map-desc" xmlns="http://www.w3.org/2000/svg">
    <title id="map-title">Как проходит заявка</title>
    <desc id="map-desc">Форма сайта передаёт заявку в Integration Hub. По её данным в Битрикс24 создаётся лид, а менеджеру приходит сообщение в Telegram.</desc>
    <defs>
        <radialGradient id="floor-light">
            <stop stop-color="#276055" stop-opacity=".64"/><stop offset="1" stop-color="#162c2a" stop-opacity="0"/>
        </radialGradient>
        <pattern id="floor-grid" width="44" height="25.4" patternUnits="userSpaceOnUse">
            <path d="m0 0 44 25.4m0-25.4L0 25.4" stroke="#9ac5af" stroke-opacity=".14" stroke-width=".65"/>
            <circle r=".95" fill="#9ac5af" opacity=".38"/>
        </pattern>
        <radialGradient id="grid-falloff"><stop offset=".28" stop-color="white"/><stop offset="1" stop-color="#222"/></radialGradient>
        <mask id="grid-mask"><rect width="600" height="355" fill="url(#grid-falloff)"/></mask>
        <linearGradient id="metal-top" x1=".08" y1="0" x2=".9" y2="1" gradientUnits="objectBoundingBox">
            <stop stop-color="#8bafa2"/><stop offset=".2" stop-color="#61877d"/><stop offset=".55" stop-color="#385e55"/><stop offset="1" stop-color="#24443e"/>
        </linearGradient>
        <linearGradient id="metal-front" x1="0%" y1="0%" x2="92%" y2="40%">
            <stop stop-color="#527669"/><stop offset=".48" stop-color="#314f47"/><stop offset=".53" stop-color="#213d37"/><stop offset="1" stop-color="#132b27"/>
        </linearGradient>
        <linearGradient id="core-top" x1="0%" y1="0%" x2="98%" y2="100%">
            <stop stop-color="#c8e2d4"/><stop offset=".15" stop-color="#adc9bb"/><stop offset=".48" stop-color="#83a698"/><stop offset=".82" stop-color="#5d8378"/><stop offset="1" stop-color="#3b695c"/>
        </linearGradient>
        <linearGradient id="light-band"><stop stop-color="#2e806c"/><stop offset=".34" stop-color="#7cf2bc"/><stop offset=".53" stop-color="#a2ffd1"/><stop offset=".85" stop-color="#48bb98"/><stop offset="1" stop-color="#205849"/></linearGradient>
        <linearGradient id="trace-light"><stop stop-color="#447968"/><stop offset=".5" stop-color="#97e3b9"/><stop offset="1" stop-color="#509781"/></linearGradient>
        <linearGradient id="trace-blue"><stop stop-color="#6eaa9a"/><stop offset="1" stop-color="#7db8ce"/></linearGradient>
        <filter id="core-shadow" x="-60%" y="-80%" width="220%" height="260%"><feGaussianBlur stdDeviation="8"/></filter>
        <g id="plate">
            <path d="M173 166v15q0 4 6 8l109 62q8 4 16 0l109-62q6-4 6-8v-15Z" fill="url(#metal-front)" stroke="#132c26" stroke-width="1.2"/>
            <path d="m178 160 110-63q8-5 16 0l110 63q10 6 0 12l-110 63q-8 5-16 0l-110-63q-10-6 0-12Z" fill="url(#metal-top)" stroke="#79978b" stroke-width="1.1"/>
            <path d="m178 174 110 63q8 5 16 0l110-63" fill="none" stroke="#99b3a4" opacity=".45"/>
        </g>
        <path id="lid" d="m178 160 110-63q8-5 16 0l110 63q10 6 0 12l-110 63q-8 5-16 0l-110-63q-10-6 0-12Z"/>
        <path id="site-trace" d="M94 136v20q0 6 6 10l93 53q5 3 10 0l42-24"/>
        <path id="crm-trace" d="m362 188 25-15q5-3 5-9v-16q0-6 6-9l76-43q5-3 5-8V76"/>
        <path id="message-trace" d="m364 227 79 46q5 3 11 0l22-13q6-3 12 0l14 8v12"/>
    </defs>
    <ellipse cx="298" cy="186" rx="300" ry="165" fill="url(#floor-light)"/>
    <rect width="600" height="355" fill="url(#floor-grid)" mask="url(#grid-mask)"/>
    <g fill="none" stroke="#709583" stroke-width=".9" opacity=".36">
        <path d="m-9 244 76-44q5-3 10 0l61 35q4 3 10 0l21-12m21 79 45-27 22 13m137-184 44-26V56l29-17m71 132 45-26 29 17m-68 87 28-16 57 32"/>
        <path d="m26 264 42-24 38 22m-8-82 83 48m71 70 39 22 66-38m75-91 57-32 25 14 38-22m-132-5 55-32" stroke-dasharray="2 4"/>
    </g>
    <g fill="#172c27" stroke="#648b79"><circle cx="169" cy="223" r="2.5"/><circle cx="467" cy="39" r="2.5"/><circle cx="106" cy="262" r="2"/></g>
    <g fill="none" stroke-linejoin="round" stroke-linecap="round">
        <g stroke="#0b1715" stroke-width="7" opacity=".8"><use href="#site-trace"/><use href="#crm-trace"/><use href="#message-trace"/></g>
        <g stroke-width="2"><use href="#site-trace" stroke="url(#trace-light)"/><use href="#crm-trace" stroke="url(#trace-light)"/><use href="#message-trace" stroke="url(#trace-blue)"/></g>
        <g class="trace-pulse" stroke-width="3.5" stroke="#bbffdc"><use class="pulse-site" href="#site-trace"/><use class="pulse-crm" href="#crm-trace"/><use class="pulse-message" href="#message-trace"/></g>
    </g>
    <path d="m168 218 127-74 139 79-132 76Z" fill="#060e0d" opacity=".9" filter="url(#core-shadow)"/>
    <g aria-hidden="true">
        <use href="#plate" transform="translate(0 44)"/>
        <path d="m174 218 114 65q8 5 16 0l114-65v4l-114 66q-8 5-16 0l-114-65Z" fill="url(#light-band)"/>
        <use href="#plate" transform="translate(0 25)"/>
        <path d="m174 199 114 65q8 5 16 0l114-65v4l-114 66q-8 5-16 0l-114-65Z" fill="url(#light-band)"/>
        <use href="#plate" transform="translate(0 4)"/>
        <use href="#lid" transform="translate(0 4)" fill="url(#core-top)" stroke="#bdd1c1" stroke-width="1.25"/>
        <g transform="matrix(.75 -.43 .75 .43 296 170)" fill="none">
            <rect x="-80" y="-80" width="160" height="160" rx="7" stroke="#344e43" opacity=".45"/>
            <rect x="-77" y="-77" width="154" height="154" rx="5" stroke="#c4dac9" opacity=".48" stroke-width=".8"/>
            <rect x="-49" y="-49" width="98" height="98" rx="11" stroke="#c8ddd1" stroke-opacity=".66" fill="#456c5f"/>
            <rect x="-46" y="-46" width="92" height="92" rx="8.5" fill="#315a4c" stroke="#273f35"/>
            <g transform="translate(-29 -29) scale(2.42)" color="#c9ffe4"><use href="#hub-glyph"/></g>
            <g stroke="#57796b" stroke-width="1.1">
                <path d="M-44-56h62l11-12h24 M-44-60h58l11-12h28 M-61 37v-62l-7-7v-12 M-56 41v-64l-7-8v-13 M-18 58h55l17-17 M-11 63h51l18-18"/>
            </g>
            <g fill="#a7bdad" stroke="#456052" stroke-width="1.5">
                <circle cx="-68" cy="-68" r="3"/><circle cx="68" cy="-68" r="3"/><circle cx="68" cy="68" r="3"/><circle cx="-68" cy="68" r="3"/>
            </g>
        </g>
        <g transform="matrix(1 .576 0 1 191 188)" fill="#182d25">
            <rect width="4" height="5" rx=".8"/><rect x="7" width="4" height="5" rx=".8"/><rect x="14" width="4" height="5" rx=".8"/><rect x="21" width="4" height="5" rx=".8"/><rect x="28" width="4" height="5" rx=".8"/>
        </g>
        <g transform="matrix(1 -.576 0 1 360 220)" fill="#a8e2c4"><rect width="9" height="2.5" rx="1"/><rect x="12" width="4" height="2.5" rx="1"/><rect x="19" width="4" height="2.5" rx="1"/></g>
    </g>
</svg>
<div class="station station-site" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#icon-site"/></svg>Форма сайта</div>
<div class="station station-crm" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#icon-crm"/></svg>Битрикс24</div>
<div class="station station-message" aria-hidden="true"><svg viewBox="0 0 24 24"><use href="#icon-plane"/></svg>Telegram</div>
