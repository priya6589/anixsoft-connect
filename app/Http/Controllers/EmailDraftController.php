<?php

namespace App\Http\Controllers;

use App\Jobs\SendOutreachEmail;
use App\Models\Contact;
use App\Models\EmailDraft;
use App\Services\ClaudeOutreachAi;
use App\Services\DraftWriter;
use App\Services\OutreachQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class EmailDraftController extends Controller
{
    public function index(Request $request): View
    {
        $status = $this->filter($request, 'status', [...array_keys(EmailDraft::STATUSES), 'all']) ?? EmailDraft::STATUS_DRAFT;
        $term = $this->searchTerm($request);

        $drafts = EmailDraft::with('contact')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            // Matches the contact (name, company, position, email) or the email's subject.
            ->when($term, fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('contact', fn ($q) => $q->search($term))
                ->orWhere('subject', 'like', "%{$term}%")))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('drafts.index', [
            'drafts' => $drafts,
            'status' => $status,
            'term' => $term,
            'counts' => EmailDraft::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function edit(Request $request, EmailDraft $draft, OutreachQueue $queue): View
    {
        return view('drafts.edit', [
            'draft' => $draft->load('contact'),
            'sendsLeftToday' => $queue->sendsLeftToday(),
            // The list page this draft was opened from: every action on it goes back there.
            'returnTo' => $this->returnTo($request),
        ]);
    }

    public function update(Request $request, EmailDraft $draft): RedirectResponse
    {
        abort_unless($draft->isEditable(), 403, 'This draft can no longer be edited.');

        $draft->update($this->validatedText($request));

        return back()->with('success', 'Draft saved.');
    }

    /**
     * Write (or rewrite) the email for one contact right away, then open it for review.
     */
    public function generate(Request $request, Contact $contact, ClaudeOutreachAi $ai, DraftWriter $writer): RedirectResponse
    {
        abort_unless($contact->canWriteEmail(), 403, 'This contact has no email address, or was already emailed.');

        if (! $ai->isConfigured()) {
            return back()->withErrors(['ai' => 'Add ANTHROPIC_API_KEY to the .env file to use the AI features.']);
        }

        $rewrite = $contact->emailDrafts()->whereIn('status', EmailDraft::UNSENT_STATUSES)->exists();

        try {
            $draft = $writer->write($contact);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['ai' => 'Claude could not write this email: '.Str::limit($e->getMessage(), 200)]);
        }

        return redirect()->route('drafts.edit', array_filter([$draft, 'return_to' => $this->returnTo($request)]))
            ->with('success', $rewrite ? 'New version written. The previous one was replaced.' : "Email written for {$contact->full_name}.");
    }

    /**
     * Approve and send. The review page posts the text on screen, so unsaved edits are kept.
     */
    public function approve(Request $request, EmailDraft $draft, OutreachQueue $queue): RedirectResponse
    {
        abort_unless($draft->canBeSent(), 403, 'Only drafts waiting for review can be approved.');

        if ($request->hasAny(['subject', 'body'])) {
            $draft->fill($this->validatedText($request));
        }

        $draft->fill(['status' => EmailDraft::STATUS_APPROVED, 'approved_at' => now(), 'error' => null])->save();
        $draft->contact->update(['status' => Contact::STATUS_APPROVED]);

        $returnTo = $this->returnTo($request);

        if ($queue->sendsLeftToday() === 0) {
            return $this->afterReview('Approved. Today\'s limit of '.config('outreach.daily_limit').' emails is reached, so it will be sent tomorrow.', $returnTo);
        }

        // Sent in this request: shared hosting has no always-on queue worker to pick it up.
        try {
            SendOutreachEmail::dispatchSync($draft->id);
        } catch (Throwable) {
            // The job's failed() saved the error: the review page shows it with "Retry sending".
            return redirect()->route('drafts.edit', array_filter([$draft, 'return_to' => $returnTo]));
        }

        return $this->afterReview("Sent to {$draft->contact->email}.", $returnTo);
    }

    public function reject(Request $request, EmailDraft $draft): RedirectResponse
    {
        abort_unless($draft->isEditable(), 403, 'This draft can no longer be rejected.');

        $draft->update(['status' => EmailDraft::STATUS_REJECTED, 'approved_at' => null]);
        // Back to qualified so a fresh draft can be generated later.
        $draft->contact->update(['status' => Contact::STATUS_QUALIFIED]);

        return $this->afterReview('Draft rejected.', $this->returnTo($request));
    }

    /**
     * @return array{subject: string, body: string}
     */
    private function validatedText(Request $request): array
    {
        return $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
    }

    /**
     * Back to the page the draft was opened from (same list page, same filters), or else
     * on to the next draft waiting for review.
     */
    private function afterReview(string $message, ?string $returnTo): RedirectResponse
    {
        if ($returnTo) {
            return redirect()->to($returnTo)->with('success', $message);
        }

        $next = EmailDraft::where('status', EmailDraft::STATUS_DRAFT)->oldest('id')->first();

        return ($next ? redirect()->route('drafts.edit', $next) : redirect()->route('drafts.index'))
            ->with('success', $message);
    }
}
