@php($activeEmail = request()->routeIs('contacts.index') ? request('email') : null)

<div class="row g-3 mb-4">
    @foreach ([
        ['Total contacts', $stats['total'], 'people', 'primary', route('contacts.index'), null],
        ['With email', $stats['with_email'], 'envelope-check', 'success', route('contacts.index', ['email' => 'with']), 'with'],
        ['Without email', $stats['without_email'], 'envelope-x', 'warning', route('contacts.index', ['email' => 'without']), 'without'],
        ['Emails sent', $stats['emails_sent'], 'send-check', 'success', route('contacts.index', ['email' => 'sent']), 'sent'],
        ['Not sent yet', $stats['emails_unsent'], 'send-dash', 'info', route('contacts.index', ['email' => 'unsent']), 'unsent'],
        ['Imports', $stats['imports'], 'file-earmark-arrow-up', 'secondary', route('contacts.import.form'), null],
    ] as [$label, $value, $icon, $color, $link, $filter])
        <div class="col-6 col-md-4 col-xl-2">
            <a href="{{ $link }}" @class(['card shadow-sm h-100 text-decoration-none', 'border-primary border-2' => $filter && $activeEmail === $filter])>
                <div class="card-body d-flex align-items-center gap-3">
                    <i class="bi bi-{{ $icon }} fs-3 text-{{ $color }}"></i>
                    <div>
                        <div class="fs-4 fw-semibold lh-1">{{ number_format($value) }}</div>
                        <div class="small text-body-secondary">{{ $label }}</div>
                    </div>
                </div>
            </a>
        </div>
    @endforeach
</div>
