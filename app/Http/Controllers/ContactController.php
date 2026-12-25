<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\EmailDraft;
use App\Services\LinkedInContactImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class ContactController extends Controller
{
    public function index(Request $request): View
    {
        $status = $this->filter($request, 'status', array_keys(Contact::STATUSES));
        $category = $this->filter($request, 'category', [...array_keys(Contact::CATEGORIES), 'unsorted']);
        // "with" / "without" an email, or an email lookup result such as "found" or "not_found".
        // "sent" = emailed at least once, "drafts" = an email is written and ready to send.
        $email = $this->filter($request, 'email', ['with', 'without', 'sent', 'drafts', ...array_keys(Contact::EMAIL_STATUSES)]);
        // "decision_makers" = owners, executives, directors and managers together.
        $role = $this->filter($request, 'role', ['decision_makers', ...array_keys(Contact::SENIORITIES)]);

        $contacts = Contact::with('unsentDraft')
            ->withExists(['emailDrafts as ready_to_send' => fn ($q) => $q->whereIn('status', EmailDraft::UNSENT_STATUSES)])
            ->search($this->searchTerm($request))
            ->when($role === 'decision_makers', fn ($q) => $q->whereNotNull('seniority'))
            ->when($role && $role !== 'decision_makers', fn ($q) => $q->where('seniority', $role))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($category === 'unsorted', fn ($q) => $q->whereNull('classified_at'))
            ->when($category && $category !== 'unsorted', fn ($q) => $q->where('category', $category))
            ->when($email === 'with', fn ($q) => $q->whereNotNull('email'))
            ->when($email === 'without', fn ($q) => $q->whereNull('email'))
            ->when($email === 'sent', fn ($q) => $q->emailSent())
            ->when($email === 'drafts', fn ($q) => $q->hasUnsentDraft())
            ->when($email && isset(Contact::EMAIL_STATUSES[$email]), fn ($q) => $q->where('email_status', $email))
            // Emails ready to send first, then the newest contacts.
            ->orderByDesc('ready_to_send')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('contacts.index', [
            'contacts' => $contacts,
            'stats' => Contact::stats(),
            'statuses' => Contact::STATUSES,
            'categories' => Contact::CATEGORIES,
            'emailStatuses' => Contact::EMAIL_STATUSES,
            'seniorities' => Contact::SENIORITIES,
            'seniorityCounts' => Contact::whereNotNull('seniority')->selectRaw('seniority, count(*) as total')->groupBy('seniority')->pluck('total', 'seniority'),
            // Only the filters actually applied, so the form never echoes a malformed value.
            'filters' => array_filter(['q' => $this->searchTerm($request), 'role' => $role, 'status' => $status, 'category' => $category, 'email' => $email]),
        ]);
    }

    public function importForm(): View
    {
        return view('contacts.import', [
            'imports' => ContactImport::latest()->take(10)->get(),
        ]);
    }

    public function import(Request $request, LinkedInContactImporter $importer): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ], [
            'file.mimes' => 'Please upload the LinkedIn Connections.csv file.',
        ]);

        $file = $request->file('file');

        try {
            $import = $importer->import($file->getRealPath(), $file->getClientOriginalName());
        } catch (RuntimeException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('contacts.index')->with('success', sprintf(
            'Import complete: %d new, %d updated, %d skipped/unchanged (out of %d rows).',
            $import->created_count,
            $import->updated_count,
            $import->skipped_count,
            $import->total_rows,
        ));
    }
}
