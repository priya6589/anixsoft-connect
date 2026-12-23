<?php

namespace App\Http\Controllers;

use App\Jobs\FindContactEmail;
use App\Models\Contact;
use App\Services\ClaudeOutreachAi;
use App\Services\HunterEmailFinder;
use App\Services\OutreachQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class OutreachController extends Controller
{
    public function __construct(private ClaudeOutreachAi $ai, private OutreachQueue $queue) {}

    /**
     * "Find missing emails". The page asks for JSON: it gets today's contacts to search
     * (best first, up to the daily limit) and searches them one by one via findEmail(),
     * so no queue worker or cron is needed. A plain form post queues the lookups instead.
     */
    public function findEmails(Request $request, HunterEmailFinder $hunter): RedirectResponse|JsonResponse
    {
        $error = $this->lookupSetupError($hunter);

        if ($request->expectsJson()) {
            $contacts = $error ? collect() : Contact::needsEmailLookup()
                ->bestFirst()
                ->limit($this->queue->lookupsLeftToday())
                ->get(['id', 'first_name', 'last_name', 'company']);

            return response()->json([
                'error' => $error,
                'limit' => config('outreach.lookup_daily_limit'),
                'contacts' => $contacts->map(fn (Contact $contact) => [
                    'url' => route('contacts.find-email', $contact),
                    'name' => $contact->full_name,
                    'company' => $contact->company,
                ])->values(),
            ]);
        }

        if ($error) {
            return back()->withErrors(['ai' => $error]);
        }

        $count = $this->queue->queueEmailLookups();

        return back()->with('success', $count
            ? "Looking up emails for {$count} contacts, best ones first. Only verified or publicly listed emails will be saved."
            : 'No contacts are waiting for an email lookup. Use "Find email" on a contact to search again.');
    }

    /**
     * Search for one contact's email right away, also if an earlier lookup found nothing.
     */
    public function findEmail(Request $request, Contact $contact, HunterEmailFinder $hunter): RedirectResponse|JsonResponse
    {
        abort_if(filled($contact->email), 403, 'This contact already has an email.');

        if ($error = $this->lookupSetupError($hunter)) {
            return $this->lookupResult($request, 'stop', $error);
        }

        if ($contact->email_status === 'opted_out') {
            return $this->lookupResult($request, 'skipped', "{$contact->full_name} asked not to be contacted, so their email is not searched for.");
        }

        // Searching several websites can take a minute or two.
        if (function_exists('set_time_limit')) {
            set_time_limit(180);
        }

        try {
            FindContactEmail::dispatchSync($contact->id, retry: true);
        } catch (Throwable $e) {
            report($e);

            return $this->lookupResult($request, 'error', 'Could not search for this email: '.Str::limit($e->getMessage(), 200));
        }

        $contact->refresh();

        return $contact->email
            ? $this->lookupResult($request, 'found', "Found {$contact->email} for {$contact->full_name}.", $contact->email)
            : $this->lookupResult($request, 'not_found', "No reliable public email found for {$contact->full_name}.");
    }

    /**
     * Why no lookup can run right now (no key, or today's limit is used up), or null.
     */
    private function lookupSetupError(HunterEmailFinder $hunter): ?string
    {
        if (! $hunter->isConfigured() && ! $this->ai->isConfigured()) {
            return 'Add ANTHROPIC_API_KEY (web search) or HUNTER_API_KEY to the .env file to find missing emails.';
        }

        if ($this->queue->lookupsLeftToday() === 0) {
            return 'Today\'s limit of '.config('outreach.lookup_daily_limit').' email lookups is reached. Try again tomorrow.';
        }

        return null;
    }

    /**
     * JSON for the "Find missing emails" progress window, otherwise back to the page with a message.
     */
    private function lookupResult(Request $request, string $status, string $message, ?string $email = null): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['status' => $status, 'message' => $message, 'email' => $email]);
        }

        return $status === 'found'
            ? back()->with('success', $message)
            : back()->withErrors(['ai' => $message]);
    }

    public function classify(): RedirectResponse
    {
        if ($error = $this->missingKeyError()) {
            return $error;
        }

        $count = $this->queue->queueClassification();

        return back()->with('success', $count
            ? "AI sorting started for {$count} contacts. Results appear as each batch finishes."
            : 'All contacts are already sorted.');
    }

    public function generateDrafts(): RedirectResponse
    {
        if ($error = $this->missingKeyError()) {
            return $error;
        }

        if ($this->queue->draftsLeftToday() === 0) {
            return back()->withErrors(['ai' => 'Today\'s limit of '.config('outreach.daily_limit').' drafts is reached. Try again tomorrow.']);
        }

        $count = $this->queue->queueDrafts();

        return back()->with('success', $count
            ? "Writing {$count} email drafts. They will appear under Drafts for review."
            : 'No qualified contacts with an email address are waiting for a draft.');
    }

    private function missingKeyError(): ?RedirectResponse
    {
        return $this->ai->isConfigured()
            ? null
            : back()->withErrors(['ai' => 'Add ANTHROPIC_API_KEY to the .env file to use the AI features.']);
    }
}
