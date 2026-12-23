{{-- AI action buttons, in pipeline order. Pass ['only' => 'sort'|'emails'|'drafts'] to show just one. --}}
<div class="d-flex flex-wrap gap-2">
    @foreach ([
        'sort' => ['outreach.classify', 'stars', 'Run AI sorting', 'btn-outline-primary'],
        'emails' => ['outreach.emails', 'search', 'Find missing emails', 'btn-outline-primary'],
        'drafts' => ['outreach.drafts', 'pencil-square', "Write today's emails", 'btn-primary'],
    ] as $key => [$route, $icon, $label, $class])
        @if (! isset($only) || $only === $key)
            <form method="POST" action="{{ route($route) }}" @if ($key === 'emails') data-email-lookup @endif>
                @csrf
                <button type="submit" class="btn {{ $class }}">
                    <i class="bi bi-{{ $icon }} me-1"></i> {{ $label }}
                </button>
            </form>
        @endif
    @endforeach
</div>

@if (! isset($only) || $only === 'emails')
    @once
        {{-- "Find missing emails": searches today's contacts one by one from the browser, so no queue worker or cron is needed. --}}
        <div class="modal fade" id="email-lookup-modal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="email-lookup-title" aria-hidden="true">
            <div class="modal-dialog modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="email-lookup-title"><i class="bi bi-search me-1"></i> Finding missing emails</h5>
                    </div>
                    <div class="modal-body">
                        <p class="small text-body-secondary mb-2" data-lookup="intro">Getting today's contacts…</p>
                        <div class="progress mb-2" role="progressbar" aria-label="Email lookup progress">
                            <div class="progress-bar progress-bar-striped progress-bar-animated" data-lookup="bar" style="width: 0%"></div>
                        </div>
                        <div class="d-flex flex-wrap gap-3 small mb-3">
                            <span><strong data-lookup="done">0</strong> of <strong data-lookup="total">0</strong> searched</span>
                            <span class="text-success"><i class="bi bi-check-circle me-1"></i><strong data-lookup="found">0</strong> found</span>
                            <span class="text-body-secondary"><i class="bi bi-dash-circle me-1"></i><strong data-lookup="missing">0</strong> not found</span>
                        </div>
                        <div class="alert alert-warning small d-none" data-lookup="alert"></div>
                        <ul class="list-group list-group-flush small" data-lookup="log"></ul>
                    </div>
                    <div class="modal-footer">
                        <span class="small text-body-secondary me-auto" data-lookup="hint">Keep this page open. Every email found is saved right away.</span>
                        <button type="button" class="btn btn-outline-danger" data-lookup="stop"><i class="bi bi-stop-circle me-1"></i> Stop</button>
                        <button type="button" class="btn btn-primary d-none" data-lookup="close">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const PARALLEL = 3;       // searches at the same time: fast, and light on shared hosting
                const MAX_ERRORS = 3;     // stop after this many failures in a row (e.g. no Claude credits)
                const el = document.getElementById('email-lookup-modal');
                const $ = (name) => el.querySelector(`[data-lookup="${name}"]`);

                document.querySelectorAll('form[data-email-lookup]').forEach((form) => form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const token = form.querySelector('input[name=_token]').value;
                    const headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' };
                    const modal = bootstrap.Modal.getOrCreateInstance(el);
                    const state = { done: 0, found: 0, missing: 0, errors: 0, stopped: false, running: true };
                    const leaveWarning = (e) => { e.preventDefault(); e.returnValue = ''; };

                    const show = (name, value) => { $(name).textContent = value; };
                    const alertBox = (message) => { $('alert').textContent = message; $('alert').classList.remove('d-none'); };
                    const addLine = (icon, colour, text) => {
                        const li = document.createElement('li');
                        li.className = 'list-group-item px-0';
                        li.innerHTML = `<i class="bi bi-${icon} text-${colour} me-1"></i>`;
                        li.append(document.createTextNode(text));
                        $('log').prepend(li);
                    };
                    const finish = (message) => {
                        state.running = false;
                        window.removeEventListener('beforeunload', leaveWarning);
                        $('bar').classList.remove('progress-bar-animated');
                        show('hint', message);
                        $('stop').classList.add('d-none');
                        $('close').classList.remove('d-none');
                    };

                    // Fresh window for every run.
                    ['done', 'found', 'missing', 'total'].forEach((name) => show(name, 0));
                    $('bar').style.width = '0%';
                    $('bar').classList.add('progress-bar-animated');
                    $('log').innerHTML = '';
                    $('alert').classList.add('d-none');
                    $('stop').classList.remove('d-none');
                    $('stop').disabled = false;
                    $('close').classList.add('d-none');
                    show('intro', "Getting today's contacts…");
                    show('hint', 'Keep this page open. Every email found is saved right away.');
                    $('stop').onclick = () => {
                        state.stopped = true;
                        $('stop').disabled = true;
                        show('hint', 'Stopping after the searches that are running now…');
                    };
                    $('close').onclick = () => window.location.reload();
                    modal.show();

                    let list;
                    try {
                        const response = await fetch(form.action, { method: 'POST', headers });
                        if (!response.ok) throw new Error(`The server answered ${response.status}.`);
                        list = await response.json();
                    } catch (error) {
                        alertBox('Could not start: ' + error.message + ' Reload the page and try again.');
                        return finish('Nothing was searched.');
                    }

                    if (list.error) {
                        alertBox(list.error);
                        return finish('Nothing was searched.');
                    }

                    const queue = list.contacts;
                    const total = queue.length;
                    show('total', total);
                    show('intro', total
                        ? `Searching ${total} contacts without an email (best ones first, ${PARALLEL} at a time). This takes about ${Math.max(1, Math.round(total * 35 / PARALLEL / 60))} minutes.`
                        : 'No contacts are waiting for an email search. Use "Find email" on a contact to search it again.');

                    if (!total) {
                        $('bar').style.width = '100%';
                        return finish('All done.');
                    }

                    window.addEventListener('beforeunload', leaveWarning);

                    const searchOne = async (contact) => {
                        const label = contact.name + (contact.company ? ` (${contact.company})` : '');
                        let result;
                        try {
                            const response = await fetch(contact.url, { method: 'POST', headers });
                            result = response.status === 403
                                ? { status: 'skipped', message: 'Already has an email.' }
                                : (response.ok ? await response.json() : { status: 'error', message: `The server answered ${response.status}.` });
                        } catch (error) {
                            result = { status: 'error', message: 'Network error: ' + error.message };
                        }

                        state.errors = result.status === 'error' ? state.errors + 1 : 0;

                        if (result.status === 'found') {
                            state.found++;
                            addLine('check-circle-fill', 'success', `${label}: ${result.email}`);
                        } else if (result.status === 'not_found' || result.status === 'skipped') {
                            state.missing++;
                            addLine('dash-circle', 'secondary', `${label}: ${result.status === 'skipped' ? result.message : 'not found'}`);
                        } else {
                            addLine('exclamation-triangle-fill', 'warning', `${label}: ${result.message}`);
                        }

                        if (result.status === 'stop') {
                            state.stopped = true;
                            alertBox(result.message);
                        } else if (state.errors >= MAX_ERRORS) {
                            state.stopped = true;
                            alertBox(`Stopped after ${MAX_ERRORS} errors in a row. Last error: ${result.message}`);
                        }

                        state.done++;
                        show('done', state.done);
                        show('found', state.found);
                        show('missing', state.missing);
                        $('bar').style.width = Math.round(state.done / total * 100) + '%';
                    };

                    const worker = async () => {
                        while (queue.length && !state.stopped) {
                            await searchOne(queue.shift());
                        }
                    };

                    await Promise.all(Array.from({ length: Math.min(PARALLEL, total) }, worker));

                    finish(state.stopped
                        ? `Stopped. ${state.found} emails found and saved. Click "Find missing emails" again to continue.`
                        : `Finished. ${state.found} of ${total} emails found and saved.`);
                }));
            });
        </script>
    @endonce
@endif
