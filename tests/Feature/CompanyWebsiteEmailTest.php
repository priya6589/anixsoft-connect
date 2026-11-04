<?php

namespace Tests\Feature;

use App\Jobs\FindContactEmail;
use App\Models\Contact;
use App\Models\User;
use App\Services\ClaudeOutreachAi;
use App\Services\CompanyWebsiteEmailFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Finding an email by opening the company's website, like a manual search.
 */
class CompanyWebsiteEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        config(['outreach.hunter_key' => null, 'outreach.api_key' => 'test-key', 'outreach.lookup_daily_limit' => 10]);
        Http::preventStrayRequests();

        // No real DNS in tests: "internal.test" stands for a site on a private network.
        $this->app->instance(CompanyWebsiteEmailFinder::class, new class extends CompanyWebsiteEmailFinder
        {
            protected function resolveHost(string $host): array
            {
                return match (true) {
                    filter_var($host, FILTER_VALIDATE_IP) !== false => [$host],
                    $host === 'internal.test' => ['10.0.0.5'],
                    default => ['93.184.216.34'],
                };
            }
        });
    }

    /**
     * Fake Claude: $website is the company's site; the wider web search finds $broad.
     */
    private function fakeAi(?string $website, ?array $broad = null): ClaudeOutreachAi
    {
        $fake = new class($website, $broad) extends ClaudeOutreachAi
        {
            public int $websiteCalls = 0;

            public int $broadCalls = 0;

            public function __construct(private ?string $website, private ?array $broad) {}

            public function findCompanyWebsite(Contact $contact): ?string
            {
                $this->websiteCalls++;

                return $this->website;
            }

            public function findEmail(Contact $contact): ?array
            {
                $this->broadCalls++;

                return $this->broad;
            }
        };

        $this->app->instance(ClaudeOutreachAi::class, $fake);

        return $fake;
    }

    private function contact(array $attributes = []): Contact
    {
        return Contact::create($attributes + [
            'first_name' => 'Priya', 'last_name' => 'Tripathi', 'company' => 'Tripathi Fashion House',
            'position' => 'Founder & CEO', 'status' => Contact::STATUS_QUALIFIED, 'ai_score' => 90,
        ]);
    }

    private static function page(string $body): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response("<html><body>{$body}</body></html>", 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function test_finds_the_general_inbox_on_the_contact_page_linked_from_the_home_page(): void
    {
        $ai = $this->fakeAi('https://tripathifashion.test');
        Http::fake([
            'tripathifashion.test/contact-us' => self::page('Write to us: <a href="mailto:info@tripathifashion.test">info@tripathifashion.test</a> or careers@tripathifashion.test'),
            'tripathifashion.test' => self::page('<nav><a href="/shop">Shop</a> <a href="/contact-us">Contact Us</a></nav> Built by <a href="mailto:hello@webagency.test">webagency</a> <a href="mailto:hi@otheragency.test">x</a>'),
            '*' => Http::response('', 404),
        ]);
        $contact = $this->contact();

        $this->post(route('contacts.find-email', $contact))->assertSessionHas('success');

        $contact->refresh();
        $this->assertSame('info@tripathifashion.test', $contact->email);
        $this->assertSame('company', $contact->email_status);
        $this->assertSame('web', $contact->email_source);
        $this->assertSame('https://tripathifashion.test/contact-us', $contact->email_source_url);
        $this->assertSame('https://tripathifashion.test', $contact->website_url);
        $this->assertSame(0, $ai->broadCalls, 'the website had it: no wider search needed');

        $this->get(route('contacts.index'))->assertSee('Company email')->assertSee('title="Company website: https://tripathifashion.test"', false);
    }

    public function test_the_persons_own_address_beats_the_general_inbox(): void
    {
        $this->fakeAi(null);
        Http::fake([
            'acme.test/about' => self::page('Our team: <p>Priya Tripathi, CEO - priya.t [at] acme [dot] test</p>'),
            'acme.test' => self::page('<a href="/about">About</a> Contact: contact@acme.test'),
            '*' => Http::response('', 404),
        ]);
        $contact = $this->contact(['website_url' => 'https://acme.test']);

        FindContactEmail::dispatchSync($contact->id);

        $contact->refresh();
        $this->assertSame('priya.t@acme.test', $contact->email);
        $this->assertSame('found', $contact->email_status);
        $this->assertSame('https://acme.test/about', $contact->email_source_url);
    }

    public function test_reads_cloudflare_protected_and_free_mail_addresses_of_small_businesses(): void
    {
        $finder = app(CompanyWebsiteEmailFinder::class);
        $key = 0x2a;
        $hex = sprintf('%02x', $key).implode('', array_map(fn ($c) => sprintf('%02x', ord($c) ^ $key), str_split('sales@shop.test')));

        $this->assertSame(['sales@shop.test'], $finder->emailsIn('<a href="/cdn-cgi/l/email-protection" data-cfemail="'.$hex.'">[email&#160;protected]</a>'));
        $this->assertSame([], $finder->emailsIn('<img src="logo@2x.png"> noreply@shop.test you@example.com'));

        // A shop that only lists one Gmail address: that is its inbox.
        Http::fake(['boutique.test*' => self::page('Call or mail: tripathiboutique@gmail.com')]);
        $found = $finder->find($this->contact(['first_name' => 'Anita', 'last_name' => 'Rao']), 'boutique.test');
        $this->assertSame(['email' => 'tripathiboutique@gmail.com', 'source_url' => 'https://boutique.test', 'type' => 'company'], $found);
    }

    public function test_falls_back_to_the_wider_web_search_when_the_website_has_no_email(): void
    {
        $ai = $this->fakeAi('https://nomail.test', ['email' => 'priya@tripathi.blog', 'source_url' => 'https://tripathi.blog/about', 'type' => 'person']);
        Http::fake(['*' => self::page('Welcome! Fill in our contact form.')]);
        $contact = $this->contact();

        FindContactEmail::dispatchSync($contact->id);

        $this->assertSame('priya@tripathi.blog', $contact->fresh()->email);
        $this->assertSame(1, $ai->websiteCalls);
        $this->assertSame(1, $ai->broadCalls);
    }

    public function test_never_opens_addresses_on_the_servers_own_network(): void
    {
        $finder = app(CompanyWebsiteEmailFinder::class);
        Http::fake(['*' => self::page('admin@intranet.test')]);

        foreach (['http://127.0.0.1', 'http://169.254.169.254/latest/meta-data', 'http://internal.test', 'https://acme.test:8443', 'ftp://acme.test'] as $url) {
            $this->assertNull($finder->find($this->contact(), $url), $url);
        }

        // Nor when a public site redirects there.
        Http::fake([
            'public.test' => Http::response('', 302, ['Location' => 'http://10.0.0.5/admin']),
            '*' => self::page('admin@intranet.test'),
        ]);
        $this->assertNull($finder->find($this->contact(), 'https://public.test'));

        Http::assertNotSent(fn (Request $request) => ! str_contains($request->url(), 'public.test'));
    }

    public function test_follows_a_redirect_to_the_real_site_and_stops_after_a_few_pages(): void
    {
        $finder = app(CompanyWebsiteEmailFinder::class);
        Http::fake([
            'http://acme.test' => Http::response('', 301, ['Location' => 'https://www.acme.test/']),
            'https://www.acme.test/' => self::page(collect(range(1, 10))->map(fn ($i) => "<a href=\"/contact-{$i}\">Contact {$i}</a>")->implode(' ')),
            '*' => self::page('Nothing here'),
        ]);

        $this->assertNull($finder->find($this->contact(), 'http://acme.test'));
        $this->assertLessThanOrEqual(8, count(Http::recorded()), 'a handful of pages, not the whole site');
    }
}
