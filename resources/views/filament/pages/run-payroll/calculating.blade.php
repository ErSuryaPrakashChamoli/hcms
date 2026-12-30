{{-- While pay is worked out: how many people are done, as the server counts them (PayrollRunProgress). --}}
<div class="pos-run-calc" x-show="busy" x-cloak x-transition.opacity.duration.200ms wire:ignore>
    <div class="pos-run-calc-card" role="dialog" aria-modal="true" aria-labelledby="pos-run-calc-title" tabindex="-1" x-ref="calc">
        <div class="pos-run-calc-ring" x-bind:style="`--pct: ${pct}`" x-bind:data-idle="total === 0 ? '' : null">
            <svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-track" /><circle cx="18" cy="18" r="15.9" pathLength="100" class="is-fill" /></svg>
            <span><strong x-text="total ? pct + '%' : ''"></strong></span>
        </div>
        <p class="pos-run-calc-title" id="pos-run-calc-title" x-text="finished ? 'Done' : 'Calculating pay'">Calculating pay</p>
        <p class="pos-run-calc-count" role="status" x-text="total ? `${done.toLocaleString('en-IN')} of ${total.toLocaleString('en-IN')} people` : 'Getting everyone ready'"></p>
        <p class="pos-run-calc-net" x-show="net > 0" x-text="money(net)"></p>
    </div>
</div>
