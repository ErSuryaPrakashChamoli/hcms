{{-- A letter sent to an employee (EmployeeLetterController). $state: open | signed | waiting | declined | expired | unavailable. --}}
@if ($state === 'unavailable')
    <x-letters.layout title="Letter"><div class="card"><h1>This letter is not available</h1><p class="muted">Ask HR to send it again.</p></div></x-letters.layout>
@else
    <x-letters.layout :title="$letter->number" :heading="$company ?: config('humiq.name')" :subheading="$letter->number.' · '.$letter->subject">
        @if ($state === 'signed')
            <div class="card" data-letter-state="signed">
                <h1>Signed</h1>
                <p class="muted">{{ $passwordRule }}</p>
                <div class="row">
                    <a class="button primary" href="{{ $copyLink }}">Download signed copy</a>
                    @if ($workspace)<a class="button" href="{{ $workspace }}">Open {{ config('humiq.name') }}</a>@endif
                </div>
            </div>
        @elseif ($state === 'waiting')
            <div class="card" data-letter-state="waiting"><h1>Signed</h1><p class="muted">Others still have to sign. Your copy comes by e-mail.</p></div>
        @elseif ($state === 'declined')
            <div class="card" data-letter-state="declined"><h1>You did not accept this letter</h1><p class="muted">HR has been told. Contact HR to get your access back.</p></div>
        @elseif ($state === 'expired')
            <div class="card" data-letter-state="expired"><h1>This link has expired</h1><p class="muted">Ask HR to send the letter again.</p></div>
        @else
            <div class="card letter">
                @if ($page !== null)
                    {{-- Sandboxed without scripts; same-origin only so its height can be read and the whole letter shows. --}}
                    <iframe id="letter" sandbox="allow-same-origin" srcdoc="{{ $page }}" title="Letter"></iframe>
                @else
                    <div class="text">{{ $text }}</div>
                @endif
                @if ($authority)
                    <div class="authority">
                        @if ($authority['company'] !== '')<p>For {{ $authority['company'] }}</p>@endif
                        @if ($authority['image'])<img src="{{ $authority['image'] }}" alt="Signature of {{ $authority['name'] }}">@endif
                        <strong>{{ $authority['name'] }}</strong>
                        @if ($authority['designation'])<span>{{ $authority['designation'] }}</span>@endif
                    </div>
                @endif
            </div>
            @if ($fileLink)
                <p><a class="button" href="{{ $fileLink }}">Download the Word letter</a></p>
            @endif

            <form id="sign" class="card" data-letter-state="open" data-action="{{ $action }}" novalidate>
                <div data-mode="accept">
                    <label class="check"><input type="checkbox" id="consent"> <span>{{ $consent }}</span></label>
                    <div class="field"><label for="name">Full name</label><input type="text" id="name" autocomplete="name" placeholder="{{ $step->name }}" maxlength="255"></div>
                    <div class="field">
                        <span class="label" id="signature-label">Signature</span>
                        <div class="tabs" role="group" aria-labelledby="signature-label">
                            <button type="button" data-kind="drawn" aria-pressed="true">Draw</button>
                            <button type="button" data-kind="typed" aria-pressed="false">Type</button>
                        </div>
                        <div class="pad" id="pad"><canvas id="canvas" aria-label="Draw your signature"></canvas><button type="button" id="clear">Clear</button></div>
                        <div class="typed" id="typed" hidden></div>
                    </div>
                </div>
                @if ($declinable)
                    <div data-mode="decline" hidden>
                        <h1>Do not accept this letter</h1>
                        <p class="warn">Your access to {{ config('humiq.name') }} stops at once and HR is told.</p>
                        <div class="field"><label for="reason">Why</label><textarea id="reason" rows="3" maxlength="500"></textarea></div>
                    </div>
                @endif
                <div class="field">
                    <label for="code">Code from your e-mail</label>
                    <div class="row">
                        <input type="text" id="code" class="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6">
                        <button type="button" id="send">Send code</button>
                        <span class="muted" id="sent" role="status">{{ $sendTo }}</span>
                    </div>
                </div>
                <p class="error" id="error" role="alert" hidden></p>
                <div class="row">
                    <button type="submit" class="primary" data-mode="accept">{{ $declinable ? 'Accept and sign' : 'Sign' }}</button>
                    @if ($declinable)
                        <button type="button" class="quiet-danger" data-mode="accept" data-to="decline">I do not accept</button>
                        <button type="submit" class="danger" data-mode="decline" hidden>Do not accept</button>
                        <button type="button" data-mode="decline" data-to="accept" hidden>Back</button>
                    @endif
                </div>
            </form>

            <script>
                (() => {
                    const $ = (id) => document.getElementById(id);
                    const form = $('sign'), error = $('error'), canvas = $('canvas'), pen = canvas.getContext('2d');
                    let mode = 'accept', kind = 'drawn', drawn = false, down = false, busy = false;

                    const frame = $('letter');
                    if (frame) {
                        const fit = () => { try { frame.style.height = '0';
                        frame.style.height = (frame.contentDocument.documentElement.scrollHeight + 24) + 'px'; } catch (e) { /* keeps its own scroll */ } };
                        frame.addEventListener('load', fit);
                        window.addEventListener('resize', fit);
                        fit();
                    }

                    // The drawing keeps its size: the canvas is sized once, when the page opens.
                    const scale = Math.min(window.devicePixelRatio || 1, 2);
                    canvas.width = Math.round(canvas.clientWidth * scale);
                    canvas.height = Math.round(canvas.clientHeight * scale);
                    const clear = () => { pen.fillStyle = '#fff'; pen.fillRect(0, 0, canvas.width, canvas.height); drawn = false; };
                    clear();
                    pen.lineWidth = 2.6 * scale; pen.lineCap = 'round'; pen.lineJoin = 'round'; pen.strokeStyle = '#14213d';
                    const at = (e) => { const r = canvas.getBoundingClientRect(); return [(e.clientX - r.left) * canvas.width / r.width, (e.clientY - r.top) * canvas.height / r.height]; };
                    canvas.addEventListener('pointerdown', (e) => { down = true; canvas.setPointerCapture(e.pointerId); pen.beginPath(); pen.moveTo(...at(e)); });
                    canvas.addEventListener('pointermove', (e) => { if (down) { pen.lineTo(...at(e)); pen.stroke(); drawn = true; } });
                    ['pointerup', 'pointercancel'].forEach((n) => canvas.addEventListener(n, () => { down = false; }));
                    $('clear').addEventListener('click', clear);

                    const typed = () => { $('typed').textContent = $('name').value || '\u00a0'; };
                    $('name').addEventListener('input', typed);
                    document.querySelectorAll('[data-kind]').forEach((tab) => tab.addEventListener('click', () => {
                        kind = tab.dataset.kind;
                        document.querySelectorAll('[data-kind]').forEach((t) => t.setAttribute('aria-pressed', String(t === tab)));
                        $('pad').hidden = kind !== 'drawn';
                        $('typed').hidden = kind !== 'typed';
                        typed();
                    }));

                    const say = (message) => { error.textContent = message; error.hidden = ! message; };
                    const post = async (data) => {
                        const response = await fetch(form.dataset.action, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(data) });
                        const body = await response.json().catch(() => ({}));
                        if (! response.ok) { throw new Error(response.status === 429 ? 'Too many tries. Wait a minute.' : (body.message || 'That did not work. Try again.')); }
                        return body;
                    };

                    document.querySelectorAll('[data-to]').forEach((button) => button.addEventListener('click', () => {
                        mode = button.dataset.to;
                        form.querySelectorAll('[data-mode]').forEach((part) => { part.hidden = part.dataset.mode !== mode; });
                        say('');
                    }));

                    $('send').addEventListener('click', async () => {
                        const button = $('send');
                        button.disabled = true;
                        say('');
                        try {
                            const { sent_to, wait } = await post({ do: 'code' });
                            $('sent').textContent = 'Sent to ' + sent_to;
                            $('code').focus();
                            let left = wait;
                            const tick = () => { button.textContent = left > 0 ? 'Send again in ' + left : 'Send again'; button.disabled = left > 0; if (left-- > 0) { setTimeout(tick, 1000); } };
                            tick();
                        } catch (e) { say(e.message); button.disabled = false; }
                    });

                    form.addEventListener('submit', async (event) => {
                        event.preventDefault();
                        if (busy) { return; }
                        const code = $('code').value.replace(/\D/g, '');
                        if (mode === 'accept' && ! $('consent').checked) { return say('Confirm that you have read and understood the letter.'); }
                        if (mode === 'accept' && kind === 'drawn' && ! drawn) { return say('Sign the letter first.'); }
                        if (code.length !== 6) { return say('Enter the 6-digit code from your e-mail.'); }
                        busy = true;
                        const submit = form.querySelector('button[type=submit][data-mode=' + mode + ']');
                        submit.disabled = true;
                        say('');
                        try {
                            await post(mode === 'accept'
                                ? { do: 'accept', consent: true, name: $('name').value, signature_kind: kind, signature: kind === 'drawn' ? canvas.toDataURL('image/png') : null, code }
                                : { do: 'decline', reason: $('reason').value, code });
                            window.location.reload();
                        } catch (e) { say(e.message); submit.disabled = false; busy = false; }
                    });
                })();
            </script>
        @endif
    </x-letters.layout>
@endif
