@extends('layouts.app')

@section('title', 'Contacts')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <h1 class="h3 mb-0">Contacts</h1>
        <div class="d-flex flex-wrap gap-2">
            @include('outreach._actions')
            <a href="{{ route('contacts.import.form') }}" class="btn btn-outline-secondary">
                <i class="bi bi-upload me-1"></i> Import LinkedIn CSV
            </a>
        </div>
    </div>

    @include('outreach._errors')

    @include('contacts._stats')

    <div class="card shadow-sm">
        <div class="card-body border-bottom">
            <form method="GET" action="{{ route('contacts.index') }}" class="row g-2">
                <div class="col-12 col-lg">
                    <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control"
                           placeholder="Search name, company, position, email…">
                </div>
                <div class="col-6 col-md-3 col-lg-2">
                    <select name="role" class="form-select" title="Role from the LinkedIn position">
                        <option value="">All roles</option>
                        <option value="decision_makers" @selected(($filters['role'] ?? null) === 'decision_makers')>
                            Decision makers ({{ $seniorityCounts->sum() }})
                        </option>
                        @foreach ($seniorities as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['role'] ?? null) === $value)>
                                {{ $label }} ({{ $seniorityCounts[$value] ?? 0 }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-2">
                    <select name="status" class="form-select">
                        <option value="">All statuses</option>
                        @foreach ($statuses as $value => [$label])
                            <option value="{{ $value }}" @selected(($filters['status'] ?? null) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-2">
                    <select name="category" class="form-select">
                        <option value="">All categories</option>
                        @foreach ($categories as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['category'] ?? null) === $value)>{{ $label }}</option>
                        @endforeach
                        <option value="unsorted" @selected(($filters['category'] ?? null) === 'unsorted')>Not sorted</option>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-2">
                    <select name="email" class="form-select">
                        <option value="">Any email</option>
                        <option value="with" @selected(($filters['email'] ?? null) === 'with')>Has email</option>
                        <option value="without" @selected(($filters['email'] ?? null) === 'without')>No email</option>
                        <optgroup label="Outreach">
                            <option value="sent" @selected(($filters['email'] ?? null) === 'sent')>Email sent</option>
                            <option value="drafts" @selected(($filters['email'] ?? null) === 'drafts')>Draft ready</option>
                        </optgroup>
                        <optgroup label="Email lookup">
                            @foreach ($emailStatuses as $value => [$label])
                                <option value="{{ $value }}" @selected(($filters['email'] ?? null) === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-lg-auto d-flex gap-2">
                    <button type="submit" class="btn btn-outline-primary flex-fill">Filter</button>
                    @if ($filters)
                        <a href="{{ route('contacts.index') }}" class="btn btn-outline-secondary" title="Clear filters">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    @endif
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Name</th>
                        <th>Position</th>
                        <th>Company</th>
                        <th>Email</th>
                        <th>AI category</th>
                        <th>Status</th>
                        <th class="text-nowrap">Connected on</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($contacts as $contact)
                        <tr>
                            <td class="fw-semibold text-nowrap">
                                {{ $contact->full_name ?: '—' }}
                                @if ($contact->linkedin_url)
                                    <a href="{{ $contact->linkedin_url }}" target="_blank" rel="noopener" class="ms-1" title="LinkedIn profile">
                                        <i class="bi bi-linkedin"></i>
                                    </a>
                                @endif
                            </td>
                            <td class="small">
                                {{ $contact->position ?: '—' }}
                                @if ($role = $contact->seniorityLabel())
                                    <span class="badge text-bg-light border text-nowrap">{{ $role }}</span>
                                @endif
                            </td>
                            <td class="small">
                                {{ $contact->company ?: '—' }}
                                @if ($contact->website_url)
                                    <a href="{{ $contact->website_url }}" target="_blank" rel="noopener noreferrer" class="ms-1" title="Company website: {{ $contact->website_url }}">
                                        <i class="bi bi-globe"></i>
                                    </a>
                                @endif
                            </td>
                            <td class="small">
                                @if ($contact->email)
                                    <a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a>
                                    @if ($contact->email_source === 'hunter')
                                        <span class="badge text-bg-success" title="Found and verified by Hunter">Hunter</span>
                                    @elseif ($contact->email_source === 'web')
                                        <a href="{{ $contact->email_source_url }}" target="_blank" rel="noopener noreferrer"
                                           class="badge text-bg-info text-decoration-none"
                                           title="{{ $contact->email_status === 'company' ? 'General inbox on the company website' : 'Found on a public web page' }} – click to see where">
                                            {{ $contact->email_status === 'company' ? 'Company' : 'Web' }} <i class="bi bi-box-arrow-up-right"></i>
                                        </a>
                                    @endif
                                @else
                                    @if ($emailStatus = $contact->emailStatusBadge())
                                        <span class="badge text-bg-{{ $emailStatus[1] }}">{{ $emailStatus[0] }}</span>
                                    @else
                                        <span class="text-body-secondary">Not available</span>
                                    @endif
                                    @if ($contact->email_status !== 'opted_out')
                                        <form method="POST" action="{{ route('contacts.find-email', $contact) }}" class="d-inline" data-busy="Searching…">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-primary py-0 ms-1" title="Search the internet for this person's email now">
                                                <i class="bi bi-search me-1"></i>{{ $contact->email_checked_at ? 'Search again' : 'Find email' }}
                                            </button>
                                        </form>
                                    @endif
                                @endif
                            </td>
                            <td class="small text-nowrap" @if ($contact->ai_reason) title="{{ $contact->ai_reason }}" @endif>
                                @if ($contact->classified_at)
                                    {{ $contact->categoryLabel() }}
                                    <span class="badge text-bg-light border">{{ $contact->ai_score }}</span>
                                @else
                                    <span class="text-body-secondary">Not sorted</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge text-bg-{{ $contact->statusColor() }}">{{ $contact->statusLabel() }}</span>
                                @if ($draft = $contact->unsentDraft)
                                    <div class="d-flex gap-1 mt-1">
                                        <form method="POST" action="{{ route('drafts.approve', $draft) }}" data-busy="Sending…"
                                              data-confirm="Send this email to {{ $contact->email }} now? Click Review first to read it.">
                                            @csrf
                                            <input type="hidden" name="return_to" value="{{ request()->fullUrl() }}">
                                            <button type="submit" class="btn btn-sm btn-success py-0 text-nowrap" title="Subject: {{ $draft->subject }}">
                                                <i class="bi bi-send me-1"></i>{{ $draft->status === \App\Models\EmailDraft::STATUS_DRAFT ? 'Send' : $draft->sendButtonLabel() }}
                                            </button>
                                        </form>
                                        <a href="{{ route('drafts.edit', [$draft, 'return_to' => request()->fullUrl()]) }}" class="btn btn-sm btn-outline-secondary py-0" title="Read or edit the email first">
                                            Review
                                        </a>
                                    </div>
                                @endif
                            </td>
                            <td class="small text-nowrap">{{ $contact->connected_on?->format('d M Y') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-body-secondary py-5">
                                @if ($filters)
                                    No contacts match these filters.
                                @else
                                    No contacts yet. <a href="{{ route('contacts.import.form') }}">Import your LinkedIn CSV</a> to get started.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($contacts->hasPages())
            <div class="card-footer bg-body">
                {{ $contacts->links() }}
            </div>
        @endif
    </div>
@endsection
