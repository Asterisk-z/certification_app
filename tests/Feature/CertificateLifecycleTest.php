<?php

namespace Tests\Feature;

use App\Enums\CertificateStatus;
use App\Enums\UserRole;
use App\Jobs\ExpireCertificatesJob;
use App\Jobs\SendCertificateJob;
use App\Mail\CertificateIssuedMail;
use App\Mail\CertificateRevokedMail;
use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Group;
use App\Models\Organization;
use App\Models\Recipient;
use App\Models\User;
use App\Services\CertificateRenderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CertificateLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private CertificateTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->template = CertificateTemplate::factory()->ready()->create([
            'user_id' => $this->admin->id,
            'code' => 'HSE',
        ]);
    }

    public function test_send_to_group_queues_certificates(): void
    {
        Queue::fake();
        $group = Group::factory()->create();
        $group->recipients()->attach(Recipient::factory()->count(3)->create());

        $response = $this->actingAs($this->admin)->postJson(
            "/api/admin/templates/{$this->template->uuid}/send",
            [
                'group_uuid' => $group->uuid,
                'completion_date' => '2026-05-01',
                'issue_date' => '2026-06-01',
            ]
        );

        $response->assertCreated()->assertJsonPath('count', 3);
        $this->assertEquals(3, Certificate::where('status', CertificateStatus::Queued)->count());
        Queue::assertPushed(SendCertificateJob::class, 3);

        // Numbers are random (non-sequential) but unique and prefixed by the
        // template code.
        $numbers = Certificate::pluck('certificate_number');
        $this->assertCount(3, $numbers->unique());
        $numbers->each(fn ($number) => $this->assertMatchesRegularExpression('/^HSE-[A-Z2-9]{8}$/', $number));
    }

    public function test_send_to_individual_recipients(): void
    {
        Queue::fake();
        $recipients = Recipient::factory()->count(2)->create();

        $this->actingAs($this->admin)->postJson(
            "/api/admin/templates/{$this->template->uuid}/send",
            [
                'recipient_uuids' => $recipients->pluck('uuid')->all(),
                'completion_date' => '2026-05-01',
                'issue_date' => '2026-06-01',
            ]
        )->assertCreated()->assertJsonPath('count', 2);
    }

    public function test_send_job_marks_certificate_sent_and_logs_mail(): void
    {
        Mail::fake();
        $this->mock(CertificateRenderService::class, function ($mock) {
            $mock->shouldReceive('pdf')->andReturn('certificates/fake.pdf');
            $mock->shouldReceive('png')->andReturn('certificates/fake.png');
        });

        $certificate = Certificate::factory()->create([
            'certificate_template_id' => $this->template->id,
            'status' => CertificateStatus::Queued,
        ]);

        (new SendCertificateJob($certificate->id))->handle(app(CertificateRenderService::class));

        $certificate->refresh();
        $this->assertEquals(CertificateStatus::Sent, $certificate->status);
        $this->assertNotNull($certificate->sent_at);
        Mail::assertSent(CertificateIssuedMail::class);
        $this->assertDatabaseHas('mail_logs', ['certificate_id' => $certificate->id, 'status' => 'sent']);
    }

    public function test_failed_job_marks_certificate_failed(): void
    {
        $certificate = Certificate::factory()->create([
            'certificate_template_id' => $this->template->id,
            'status' => CertificateStatus::Queued,
        ]);

        (new SendCertificateJob($certificate->id))->failed(new \RuntimeException('SMTP down'));

        $certificate->refresh();
        $this->assertEquals(CertificateStatus::Failed, $certificate->status);
        $this->assertStringContainsString('SMTP down', $certificate->send_error);
        $this->assertDatabaseHas('mail_logs', ['certificate_id' => $certificate->id, 'status' => 'failed']);
    }

    public function test_resend_failed_certificate(): void
    {
        Queue::fake();
        $certificate = Certificate::factory()->create([
            'certificate_template_id' => $this->template->id,
            'status' => CertificateStatus::Failed,
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/resend")
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(SendCertificateJob::class, 1);
    }

    public function test_retry_queued_certificate_redispatches_job(): void
    {
        Queue::fake();
        $certificate = Certificate::factory()->create([
            'certificate_template_id' => $this->template->id,
            'status' => CertificateStatus::Queued,
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/resend")
            ->assertOk()
            ->assertJsonPath('status', 'queued');

        Queue::assertPushed(SendCertificateJob::class, 1);
    }

    public function test_revoke_and_unrevoke(): void
    {
        Mail::fake();
        $certificate = Certificate::factory()->sent()->create(['certificate_template_id' => $this->template->id]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/revoke", ['reason' => 'Issued in error'])
            ->assertOk()
            ->assertJsonPath('status', 'revoked');

        Mail::assertSent(CertificateRevokedMail::class);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/unrevoke")
            ->assertOk()
            ->assertJsonPath('status', 'sent');
    }

    public function test_renew_creates_new_certificate_with_same_data(): void
    {
        // The factory's completion date is relative to today; pin the clock so
        // it stays before the fixed issue dates below.
        $this->travelTo('2026-06-15');
        Queue::fake();
        $certificate = Certificate::factory()->expired()->create([
            'certificate_template_id' => $this->template->id,
            'data' => ['course_title' => 'Working at Heights'],
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/renew", ['issue_date' => '2026-06-10'])
            ->assertCreated();

        $this->assertEquals('renewed', $certificate->fresh()->status->value);
        $this->assertEquals(['course_title' => 'Working at Heights'], $response->json('data'));
        $this->assertEquals('2026-06-10', substr($response->json('issue_date'), 0, 10));
        $this->assertEquals('2027-06-10', substr($response->json('expiry_date'), 0, 10));
        $this->assertEquals($certificate->id, Certificate::where('uuid', $response->json('uuid'))->first()->renewed_from_id);
    }

    public function test_renew_accepts_custom_validity_date(): void
    {
        $this->travelTo('2026-06-15');
        Queue::fake();
        $certificate = Certificate::factory()->expired()->create(['certificate_template_id' => $this->template->id]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/renew", [
                'issue_date' => '2026-06-12',
                'expiry_date' => '2031-06-12',
            ])->assertCreated();

        $this->assertEquals('2031-06-12', substr($response->json('expiry_date'), 0, 10));

        // Expiry before issue date is rejected.
        $another = Certificate::factory()->expired()->create(['certificate_template_id' => $this->template->id]);
        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$another->uuid}/renew", [
                'issue_date' => '2026-06-12',
                'expiry_date' => '2026-06-01',
            ])->assertUnprocessable();
    }

    public function test_renew_rejects_completion_date_after_issue_date(): void
    {
        Queue::fake();
        $certificate = Certificate::factory()->expired()->create(['certificate_template_id' => $this->template->id]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/renew", [
                'issue_date' => '2026-06-10',
                'completion_date' => '2026-06-12',
            ])->assertUnprocessable();
    }

    public function test_renewed_credential_regenerates_from_template(): void
    {
        $this->travelTo('2026-06-15');
        Queue::fake();
        $certificate = Certificate::factory()->expired()->create([
            'certificate_template_id' => $this->template->id,
            'pdf_path' => 'certificates/old.pdf',
            'png_path' => 'certificates/old.png',
            'uploaded_file_path' => 'certificates/uploads/old-manual.pdf',
        ]);

        $response = $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/renew", ['issue_date' => '2026-06-12'])
            ->assertCreated();

        // The renewed credential carries no cached document — it re-renders
        // from the template when sent.
        $new = Certificate::where('uuid', $response->json('uuid'))->first();
        $this->assertNull($new->pdf_path);
        $this->assertNull($new->png_path);
        $this->assertNull($new->uploaded_file_path);
        $this->assertEquals($this->template->id, $new->certificate_template_id);
    }

    public function test_renew_rejected_for_credential_without_template(): void
    {
        $certificate = Certificate::factory()->sent()->create([
            'certificate_template_id' => null,
            'title' => 'Offline credential',
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/renew", ['issue_date' => '2026-06-12'])
            ->assertUnprocessable();
    }

    public function test_soft_delete_restore_and_deleted_listing(): void
    {
        $certificate = Certificate::factory()->sent()->create(['certificate_template_id' => $this->template->id]);

        $this->actingAs($this->admin)->deleteJson("/api/admin/certificates/{$certificate->uuid}")->assertOk();
        $this->assertSoftDeleted('certificates', ['id' => $certificate->id]);

        $this->actingAs($this->admin)
            ->getJson('/api/admin/certificates?status=deleted')
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/restore")
            ->assertOk();
        $this->assertNull($certificate->fresh()->deleted_at);
    }

    public function test_a_deleted_credential_keeps_its_number_reserved(): void
    {
        $recipient = Recipient::factory()->create();
        $certificate = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'certificate_number' => 'HELD-001',
        ]);

        $this->actingAs($this->admin)->deleteJson("/api/admin/certificates/{$certificate->uuid}")->assertOk();

        // Deleted is restorable, so the number is not free yet.
        $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', [
            'template_uuid' => $this->template->uuid,
            'recipient_uuid' => $recipient->uuid,
            'certificate_number' => 'HELD-001',
            'issue_date' => '2026-06-01',
        ])->assertUnprocessable();
    }

    public function test_only_a_deleted_credential_can_be_archived_and_archiving_is_permanent(): void
    {
        $certificate = Certificate::factory()->sent()->create(['certificate_template_id' => $this->template->id]);

        // A live credential must be deleted first.
        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/archive")
            ->assertNotFound();

        $this->actingAs($this->admin)->deleteJson("/api/admin/certificates/{$certificate->uuid}")->assertOk();
        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/archive")
            ->assertOk();

        $archived = Certificate::withTrashed()->find($certificate->id);
        $this->assertTrue($archived->isArchived());
        $this->assertNotNull($archived->archived_at);

        // It leaves the Deleted tab for the admin-only Archived tab, and the
        // admin can still open it.
        $this->actingAs($this->admin)->getJson('/api/admin/certificates?status=deleted')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($this->admin)->getJson('/api/admin/certificates?status=archived')
            ->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($this->admin)->getJson("/api/admin/certificates/{$certificate->uuid}")
            ->assertOk()->assertJsonPath('certificate_number', $certificate->certificate_number);
        $this->actingAs($this->admin)->getJson('/api/admin/dashboard/stats')
            ->assertOk()->assertJsonPath('totals.deleted', 0)->assertJsonPath('totals.archived', 1);

        // No way back: single restore, bulk restore and the model all refuse.
        $this->actingAs($this->admin)
            ->postJson("/api/admin/certificates/{$certificate->uuid}/restore")
            ->assertNotFound();
        $this->actingAs($this->admin)->postJson('/api/admin/certificates/bulk', [
            'action' => 'restore',
            'uuids' => [$certificate->uuid],
        ])->assertOk()->assertJsonPath('affected', 0);
        $this->assertFalse($archived->restore());
        $this->assertSoftDeleted('certificates', ['id' => $certificate->id]);

        $this->getJson('/api/verify?number='.urlencode($certificate->certificate_number))->assertNotFound();
    }

    public function test_archived_credentials_are_visible_to_the_admin_alone(): void
    {
        $org = Organization::factory()->create();
        $orgUser = User::factory()->create(['role' => UserRole::Organization, 'organization_id' => $org->id]);
        $certificate = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'organization_id' => $org->id,
        ]);

        // Delete behaves as before for the organization: listed and viewable.
        $this->actingAs($orgUser)->deleteJson("/api/org/certificates/{$certificate->uuid}")->assertOk();
        $this->actingAs($orgUser)->getJson('/api/org/certificates?status=deleted')
            ->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($orgUser)->getJson("/api/org/certificates/{$certificate->uuid}")->assertOk();

        // Once archived it disappears for the organization entirely.
        $this->actingAs($orgUser)->postJson("/api/org/certificates/{$certificate->uuid}/archive")->assertOk();
        $this->actingAs($orgUser)->getJson('/api/org/certificates?status=deleted')
            ->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($orgUser)->getJson('/api/org/certificates?status=archived')->assertForbidden();
        $this->actingAs($orgUser)->getJson("/api/org/certificates/{$certificate->uuid}")->assertNotFound();
        $this->actingAs($orgUser)->getJson('/api/org/dashboard/stats')
            ->assertOk()->assertJsonPath('totals.deleted', 0)->assertJsonPath('totals.archived', null);

        $this->actingAs($this->admin)->getJson("/api/admin/certificates/{$certificate->uuid}")->assertOk();
    }

    public function test_an_archived_credentials_number_can_be_reused(): void
    {
        $recipient = Recipient::factory()->create();
        $old = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'certificate_number' => 'REUSE-001',
        ]);

        $this->actingAs($this->admin)->deleteJson("/api/admin/certificates/{$old->uuid}")->assertOk();
        $this->actingAs($this->admin)->postJson('/api/admin/certificates/bulk', [
            'action' => 'archive',
            'uuids' => [$old->uuid],
        ])->assertOk()->assertJsonPath('affected', 1);

        $payload = [
            'template_uuid' => $this->template->uuid,
            'recipient_uuid' => $recipient->uuid,
            'certificate_number' => 'REUSE-001',
            'completion_date' => '2026-05-01',
            'issue_date' => '2026-06-01',
        ];

        $response = $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', $payload)
            ->assertCreated()->assertJsonPath('certificate_number', 'REUSE-001');

        // Still unique among unarchived credentials.
        $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', $payload)->assertUnprocessable();

        // The archived original keeps its number on record, and the reuse can
        // itself be deleted and archived alongside it.
        $this->assertSame('REUSE-001', Certificate::withTrashed()->find($old->id)->certificate_number);
        $uuid = $response->json('uuid');
        $this->actingAs($this->admin)->deleteJson("/api/admin/certificates/{$uuid}")->assertOk();
        $this->actingAs($this->admin)->postJson("/api/admin/certificates/{$uuid}/archive")->assertOk();
        $this->assertSame(2, Certificate::archived()->where('certificate_number', 'REUSE-001')->count());
    }

    public function test_bulk_revoke_and_bulk_delete(): void
    {
        Mail::fake();
        $certificates = Certificate::factory()->count(3)->sent()->create(['certificate_template_id' => $this->template->id]);

        $this->actingAs($this->admin)->postJson('/api/admin/certificates/bulk', [
            'action' => 'revoke',
            'uuids' => $certificates->pluck('uuid')->all(),
        ])->assertOk()->assertJsonPath('affected', 3);

        $this->assertEquals(3, Certificate::where('status', CertificateStatus::Revoked)->count());

        $this->actingAs($this->admin)->postJson('/api/admin/certificates/bulk', [
            'action' => 'delete',
            'uuids' => $certificates->pluck('uuid')->all(),
        ])->assertOk()->assertJsonPath('affected', 3);

        $this->assertEquals(0, Certificate::count());
    }

    public function test_manual_certificate_with_custom_number(): void
    {
        $recipient = Recipient::factory()->create();

        $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', [
            'template_uuid' => $this->template->uuid,
            'recipient_uuid' => $recipient->uuid,
            'certificate_number' => 'CUSTOM-2026-001',
            'completion_date' => '2026-05-01',
            'issue_date' => '2026-06-01',
        ])->assertCreated()->assertJsonPath('certificate_number', 'CUSTOM-2026-001')
            ->assertJsonPath('is_manual', true);

        // Duplicate numbers are rejected.
        $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', [
            'template_uuid' => $this->template->uuid,
            'recipient_uuid' => $recipient->uuid,
            'certificate_number' => 'CUSTOM-2026-001',
            'completion_date' => '2026-05-01',
            'issue_date' => '2026-06-01',
        ])->assertUnprocessable();
    }

    public function test_manual_certificate_with_group_attaches_membership(): void
    {
        $recipient = Recipient::factory()->create();
        $group = Group::factory()->create();

        $response = $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', [
            'template_uuid' => $this->template->uuid,
            'recipient_uuid' => $recipient->uuid,
            'group_uuid' => $group->uuid,
            'issue_date' => '2026-06-01',
        ])->assertCreated();

        $certificate = Certificate::firstWhere('uuid', $response->json('uuid'));
        $this->assertSame($group->id, $certificate->group_id);
        $this->assertTrue($group->recipients()->where('recipients.id', $recipient->id)->exists());
    }

    public function test_manual_certificate_without_template_registers_uploaded_file(): void
    {
        Storage::fake('local');
        $recipient = Recipient::factory()->create();

        $response = $this->actingAs($this->admin)->post('/api/admin/certificates/manual', [
            'recipient_uuid' => $recipient->uuid,
            'title' => 'Authorized Gas Tester',
            'issue_date' => '2026-06-01',
            'file' => UploadedFile::fake()->create('cert.pdf', 200, 'application/pdf'),
        ])->assertCreated()
            ->assertJsonPath('title', 'Authorized Gas Tester')
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('template', null);

        $certificate = Certificate::firstWhere('uuid', $response->json('uuid'));
        $this->assertNull($certificate->certificate_template_id);
        $this->assertTrue($certificate->is_manual);
        $this->assertStringStartsWith('CERT-', $certificate->certificate_number);
        Storage::disk('local')->assertExists($certificate->uploaded_file_path);
    }

    public function test_manual_certificate_without_template_requires_a_title(): void
    {
        $recipient = Recipient::factory()->create();

        $this->actingAs($this->admin)->postJson('/api/admin/certificates/manual', [
            'recipient_uuid' => $recipient->uuid,
            'issue_date' => '2026-06-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('title');
    }

    public function test_search_finds_certificates_by_number_recipient_and_template(): void
    {
        $match = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'recipient_id' => Recipient::factory()->create(['full_name' => 'Alice Wonder', 'email' => 'alice@example.com'])->id,
        ]);
        Certificate::factory()->sent()->create(['certificate_template_id' => $this->template->id]);

        $this->actingAs($this->admin)
            ->getJson('/api/admin/certificates?q=alice')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.uuid', $match->uuid);

        $this->actingAs($this->admin)
            ->getJson('/api/admin/certificates?q='.$match->certificate_number)
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_download_supports_png_format(): void
    {
        Storage::fake('local');
        $certificate = Certificate::factory()->sent()->create(['certificate_template_id' => $this->template->id]);

        Storage::disk('local')->put("certificates/{$certificate->uuid}.png", 'fake-png');
        $certificate->forceFill(['png_path' => "certificates/{$certificate->uuid}.png"])->save();

        $this->actingAs($this->admin)
            ->get("/api/admin/certificates/{$certificate->uuid}/download?format=png")
            ->assertOk()
            ->assertDownload($certificate->certificate_number.'.png');
    }

    public function test_download_links_work_without_a_session(): void
    {
        Storage::fake('local');
        // Numbers may contain "/" which is illegal in a download filename.
        $certificate = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'certificate_number' => '2431/102331',
        ]);

        Storage::disk('local')->put("certificates/{$certificate->uuid}.pdf", 'fake-pdf');
        $certificate->forceFill(['pdf_path' => "certificates/{$certificate->uuid}.pdf"])->save();

        // Both the app's spelling and the public /c spelling are open: the
        // uuid is the key, so a link opened in a new tab after the session
        // expired must still download instead of bouncing to login.
        foreach (["/api/org/certificates/{$certificate->uuid}/download?format=pdf", "/c/{$certificate->uuid}/download?format=pdf"] as $url) {
            $this->get($url)->assertOk()->assertDownload('2431-102331.pdf');
        }
    }

    public function test_expiry_job_flips_overdue_sent_certificates(): void
    {
        $overdue = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'expiry_date' => now()->subDay(),
        ]);
        $valid = Certificate::factory()->sent()->create([
            'certificate_template_id' => $this->template->id,
            'expiry_date' => now()->addMonth(),
        ]);

        (new ExpireCertificatesJob)->handle();

        $this->assertEquals(CertificateStatus::Expired, $overdue->fresh()->status);
        $this->assertEquals(CertificateStatus::Sent, $valid->fresh()->status);
    }
}
