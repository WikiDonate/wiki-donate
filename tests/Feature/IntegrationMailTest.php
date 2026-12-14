<?php

namespace Tests\Feature;

use App\Mail\IntegrationMail;
use App\Models\MailIntegrationProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class IntegrationMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
    }

    private function project(array $overrides = []): MailIntegrationProject
    {
        return MailIntegrationProject::create(array_merge([
            'name' => 'theoriacenter',
            'domains' => ['theoriacenter.org', 'www.theoriacenter.org'],
            'recipient' => 'owner@theoriacenter.org',
            'is_active' => true,
        ], $overrides));
    }

    private function sendFrom(?string $origin, array $payload = [], array $headers = []): TestResponse
    {
        $requestHeaders = array_merge(['Accept' => 'application/json'], $headers);

        if ($origin !== null) {
            $requestHeaders['Origin'] = $origin;
        }

        return $this->postJson('/api/v1/integrations/mail/send', array_merge([
            'subject' => 'Contact request',
            'body' => 'Hello from the site',
        ], $payload), $requestHeaders);
    }

    public function test_allowed_origin_queues_mail_to_project_recipient(): void
    {
        $this->project();

        $this->sendFrom('https://theoriacenter.org')
            ->assertStatus(202)
            ->assertJson(['success' => true]);

        Mail::assertQueued(IntegrationMail::class, function (IntegrationMail $mail) {
            return $mail->hasTo('owner@theoriacenter.org')
                && $mail->hasSubject('Contact request')
                && $mail->emailBody === 'Hello from the site';
        });
    }

    public function test_www_domain_is_allowed_when_listed(): void
    {
        $this->project();

        $this->sendFrom('https://www.theoriacenter.org')->assertStatus(202);

        Mail::assertQueued(IntegrationMail::class, fn (IntegrationMail $mail) => $mail->hasTo('owner@theoriacenter.org'));
    }

    public function test_referer_fallback_is_allowed_when_origin_is_absent(): void
    {
        $this->project();

        $this->sendFrom(null, [], ['Referer' => 'https://theoriacenter.org/contact'])
            ->assertStatus(202);
    }

    public function test_missing_origin_is_forbidden(): void
    {
        $this->project();

        $this->sendFrom(null)->assertStatus(403);
        Mail::assertNothingQueued();
    }

    public function test_null_origin_is_forbidden(): void
    {
        $this->project();

        $this->sendFrom('null')->assertStatus(403);
        Mail::assertNothingQueued();
    }

    public function test_unlisted_origin_is_forbidden(): void
    {
        $this->project();

        $this->sendFrom('https://evil.example')->assertStatus(403);
        Mail::assertNothingQueued();
    }

    public function test_unlisted_subdomain_is_forbidden(): void
    {
        $this->project();

        $this->sendFrom('https://evil.theoriacenter.org')->assertStatus(403);
        Mail::assertNothingQueued();
    }

    public function test_inactive_project_is_forbidden(): void
    {
        $this->project(['is_active' => false]);

        $this->sendFrom('https://theoriacenter.org')->assertStatus(403);
        Mail::assertNothingQueued();
    }

    public function test_payload_cannot_override_recipient_or_project(): void
    {
        $this->project();

        $this->sendFrom('https://theoriacenter.org', [
            'to' => 'attacker@evil.example',
            'domain' => 'evil.example',
            'project_id' => 999,
        ])->assertStatus(202);

        Mail::assertQueued(IntegrationMail::class, function (IntegrationMail $mail) {
            return $mail->hasTo('owner@theoriacenter.org')
                && ! $mail->hasTo('attacker@evil.example');
        });
    }

    public function test_reply_to_is_forwarded_as_header_only(): void
    {
        $this->project();

        $this->sendFrom('https://theoriacenter.org', [
            'reply_to' => 'visitor@example.com',
        ])->assertStatus(202);

        Mail::assertQueued(IntegrationMail::class, function (IntegrationMail $mail) {
            return $mail->hasTo('owner@theoriacenter.org')
                && $mail->hasReplyTo('visitor@example.com');
        });
    }

    public function test_validation_rejects_missing_subject_and_body(): void
    {
        $this->project();

        $this->postJson('/api/v1/integrations/mail/send', [], [
            'Accept' => 'application/json',
            'Origin' => 'https://theoriacenter.org',
        ])->assertStatus(422);

        Mail::assertNothingQueued();
    }

    public function test_validation_rejects_header_injection_and_invalid_email(): void
    {
        $this->project();

        $this->sendFrom('https://theoriacenter.org', [
            'subject' => "Hello\r\nBcc: victim@example.com",
        ])->assertStatus(422);

        $this->sendFrom('https://theoriacenter.org', [
            'reply_to' => 'not-an-email',
        ])->assertStatus(422);

        Mail::assertNothingQueued();
    }

    public function test_rate_limit_returns_429_after_five_requests(): void
    {
        $this->project();

        for ($i = 0; $i < 5; $i++) {
            $this->sendFrom('https://theoriacenter.org')->assertStatus(202);
        }

        $this->sendFrom('https://theoriacenter.org')->assertStatus(429);
    }
}
