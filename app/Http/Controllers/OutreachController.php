<?php

namespace App\Http\Controllers;

use App\Jobs\FindContactEmail;
use App\Models\Contact;
use App\Services\ClaudeOutreachAi;
use App\Services\HunterEmailFinder;
use App\Services\OutreachQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Throwable;

class OutreachController extends Controller
{
    public function __construct(private ClaudeOutreachAi $ai, private OutreachQueue $queue) {}

    public function findEmails(HunterEmailFinder $hunter): RedirectResponse
    {
        if (! $hunter->isConfigured() && ! $this->ai->isConfigured()) {
            return back()->withErrors(['ai' => 'Add ANTHROPIC_API_KEY (web search) or HUNTER_API_KEY to the .env file to find missing emails.']);
        }

        if ($this->queue->lookupsLeftToday() === 0) {
            return back()->withErrors(['ai' => 'Today\'s limit of '.config('outreach.lookup_daily_limit').' email lookups is reached. Try again tomorrow.']);
        }

        $count = $this->queue->queueEmailLookups();

        return back()->with('success', $count
            ? "Looking up emails for {$count} contacts, best ones first. Only verified or publicly listed emails will be saved."
            : 'No contacts are waiting for an email lookup. Use "Find email" on a contact to search again.');
    }

    /**
     * Search for one contact's email right away, also if an earlier lookup found nothing.
     */
    public function findEmail(Contact $contact, HunterEmailFinder $hunter): RedirectResponse
    {
        abort_if(filled($contact->email), 403, 'This contact already has an email.');

        if (! $hunter->isConfigured() && ! $this->ai->isConfigured()) {
            return back()->withErrors(['ai' => 'Add ANTHROPIC_API_KEY (web search) or HUNTER_API_KEY to the .env file to find missing emails.']);
        }

        if ($contact->email_status === 'opted_out') {
            return back()->withErrors(['ai' => "{$contact->full_name} asked not to be contacted, so their email is not searched for."]);
        }

        if ($this->queue->lookupsLeftToday() === 0) {
            return back()->withErrors(['ai' => 'Today\'s limit of '.config('outreach.lookup_daily_limit').' email lookups is reached. Try again tomorrow.']);
        }

        // Searching several websites can take a minute or two.
        if (function_exists('set_time_limit')) {
            set_time_limit(180);
        }

        try {
            FindContactEmail::dispatchSync($contact->id, retry: true);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['ai' => 'Could not search for this email: '.Str::limit($e->getMessage(), 200)]);
        }

        $contact->refresh();

        return $contact->email
            ? back()->with('success', "Found {$contact->email} for {$contact->full_name}.")
            : back()->withErrors(['ai' => "No reliable public email found for {$contact->full_name}."]);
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
