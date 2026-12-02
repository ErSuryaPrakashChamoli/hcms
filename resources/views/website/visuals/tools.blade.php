{{-- Free tools: an offer letter filling in on the left, the take-home calculator's answer on the right (stacked in a menu card). --}}
<div class="ps-vis ps-v-tools">
    <div class="ps-win">
        <div class="ps-win-bar"><i></i><i></i><i></i><span></span></div>
        <div class="ps-win-main ps-v-tools-main">
            <div class="ps-v-paper">
                <div class="ps-v-paper-head"><span class="ps-v-paper-mark"></span><span><b>Northwind Labs</b><small>Bengaluru · 30 November 2026</small></span></div>
                <div class="ps-v-paper-title">Offer letter</div>
                <div>Dear <mark>Asha Srinivasan</mark>,</div>
                <div>We are pleased to offer you the role of <mark>Senior Analyst</mark>, starting <mark>1 January 2027</mark>.</div>
                <div class="ps-v-lines"><i></i><i></i><i style="width:72%"></i></div>
                <div>Your annual CTC will be <mark>₹18,00,000</mark>.</div>
                <div class="ps-v-paper-sign"><svg viewBox="0 0 84 22" aria-hidden="true"><path d="M3 15c5-9 9-11 11-4s5 7 9-2 7-8 9 0 5 6 10-3 9-5 11 1 6 6 12 1 8-6 14-2" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg><span>For Northwind Labs</span></div>
            </div>
            <div class="ps-v-calc">
                <div class="ps-v-calc-head"><b>Take-home pay</b><span class="ps-v-pill is-iris">New regime</span></div>
                <div class="ps-v-calc-in"><span>Annual CTC</span><b>₹18,00,000</b></div>
                <div class="ps-v-calc-in"><span>State</span><b>Karnataka</b></div>
                <dl>
                    <div><dt>Monthly gross</dt><dd>₹1,48,200</dd></div>
                    <div><dt>Employee PF</dt><dd>−₹1,800</dd></div>
                    <div><dt>Professional tax</dt><dd>−₹200</dd></div>
                    <div><dt>Income tax</dt><dd>−₹12,192</dd></div>
                </dl>
                <div class="ps-v-calc-out"><span>In hand each month</span><b>₹1,34,008</b></div>
            </div>
            <div class="ps-v-tools-actions"><span class="ps-v-btn">Copy text</span><span class="ps-v-chip">Print</span><span class="ps-v-chip">Save as PDF</span><span class="ps-v-note">{{ svg('heroicon-m-lock-closed') }} Stays in your browser</span></div>
        </div>
    </div>
    @include('website.visuals._float', ['pos' => 'right:-16px; top:58px', 'icon' => 'heroicon-m-check', 'title' => 'Letter ready', 'sub' => 'Copied to clipboard'])
    @include('website.visuals._float', ['pos' => 'left:-22px; bottom:-20px', 'icon' => 'heroicon-m-calculator', 'tone' => 'is-gold', 'title' => 'Statutory bonus', 'sub' => 'Worked out in seconds', 'late' => true])
</div>
