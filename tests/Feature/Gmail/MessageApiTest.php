<?php

namespace Tests\Feature\Gmail;

use App\Models\Gmail\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Runs against the real pgsql database; every change is rolled back. */
class MessageApiTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['pgsql'];

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->make(['id' => 1]));
    }

    public function test_every_endpoint_needs_a_login(): void
    {
        $id = $this->create()['id'];
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/gmail/messages')->assertUnauthorized();
        $this->getJson('/api/gmail/labels')->assertUnauthorized();
        $this->getJson("/api/gmail/messages/{$id}")->assertUnauthorized();
        $this->postJson('/api/gmail/messages')->assertUnauthorized();
        $this->putJson("/api/gmail/messages/{$id}")->assertUnauthorized();
        $this->deleteJson("/api/gmail/messages/{$id}")->assertUnauthorized();
        $this->postJson('/api/gmail/messages/bulk-delete', ['ids' => [$id]])->assertUnauthorized();
    }

    public function test_create_and_show(): void
    {
        $id = $this->create(['labels' => ['phpunit-label', 'Unread']])['id'];

        $this->getJson("/api/gmail/messages/{$id}")->assertOk()
            ->assertJsonPath('data.from', '"Zed Sender" <zed@phpunit.test>')
            ->assertJsonPath('data.to', '"Doe, Sam" <sam@phpunit.test>, bob@phpunit.test')
            ->assertJsonPath('data.sent_at', '2099-03-01T06:30:00+00:00')
            ->assertJsonPath('data.is_unread', true)
            ->assertJsonPath('data.snippet', 'Hello & welcome')
            ->assertJsonPath('data.headers.Subject', ['phpunit alpha']);
        $this->getJson('/api/gmail/messages/999999999')->assertNotFound();
    }

    public function test_update_changes_only_what_is_sent(): void
    {
        $id = $this->create()['id'];
        DB::connection('pgsql')->table('gm_messages')->where('id', $id)->update([
            'headers' => json_encode(['subject' => ['phpunit alpha'], 'X-Custom' => ['kept']]),
        ]);

        $this->putJson("/api/gmail/messages/{$id}", ['subject' => 'phpunit renamed', 'cc' => 'new@phpunit.test'])
            ->assertOk()
            ->assertJsonPath('data.subject', 'phpunit renamed')
            ->assertJsonPath('data.cc', 'new@phpunit.test')
            ->assertJsonPath('data.to', '"Doe, Sam" <sam@phpunit.test>, bob@phpunit.test')
            ->assertJsonPath('data.sent_at', '2099-03-01T06:30:00+00:00')
            ->assertJsonPath('data.body_html', '<p>Hello &amp; welcome</p>')
            ->assertJsonPath('data.headers.subject', ['phpunit renamed'])
            ->assertJsonPath('data.headers.X-Custom', ['kept']);

        $this->putJson("/api/gmail/messages/{$id}", ['cc' => ''])->assertOk()->assertJsonPath('data.cc', '');
    }

    public function test_delete_also_removes_linked_rows(): void
    {
        $ids = [$this->create()['id'], $this->create()['id'], $this->create()['id']];

        $this->deleteJson("/api/gmail/messages/{$ids[0]}")->assertNoContent();
        $this->postJson('/api/gmail/messages/bulk-delete', ['ids' => [$ids[1], $ids[2]]])
            ->assertOk()->assertExactJson(['deleted' => 2]);

        $this->assertSame(0, Message::query()->whereKey($ids)->count());
        $this->assertSame(0, DB::connection('pgsql')->table('gm_message_recipients')->whereIn('message_id', $ids)->count());
    }

    public function test_filters(): void
    {
        $a = $this->create(['labels' => ['phpunit-label', 'Unread']])['id'];
        $b = $this->create([
            'subject' => 'phpunit 100% beta',
            'from' => 'amy@phpunit.test',
            'to' => 'carol@phpunit.test',
            'sent_at' => '2099-03-02T06:30:00Z',
            'body_html' => null,
            'body_text' => 'The zyzzyva receipts arrived',
        ])['id'];
        $label = collect($this->getJson('/api/gmail/labels')->json('data'))->firstWhere('name', 'phpunit-label')['id'];

        $this->assertSame([$b, $a], $this->ids([]));
        $this->assertSame([$b], $this->ids(['subject' => '100%']));
        $this->assertSame([$a], $this->ids(['from' => 'zed s']));
        $this->assertSame([$b], $this->ids(['to' => 'CAROL@']));
        $this->assertSame([$b], $this->ids(['body' => 'zyzzyva receipt']));
        $this->assertSame([$a], $this->ids(['label_id' => $label]));
        $this->assertSame([$a], $this->ids(['unread' => 1]));
        $this->assertSame([$b], $this->ids(['unread' => 0]));
        $this->assertSame([], $this->ids(['has_attachments' => 1]));
        $this->assertSame([$b], $this->ids(['sent_from' => '2099-03-02T01:30:00-05:00']));
        $this->assertSame([$a], $this->ids(['sent_before' => '2099-03-02T01:30:00-05:00']));
    }

    public function test_sorting_and_paging(): void
    {
        $a = $this->create()['id'];
        $b = $this->create(['subject' => 'phpunit beta', 'from' => 'amy@phpunit.test', 'body_html' => 'x'])['id'];

        $this->assertSame([$a, $b], $this->ids(['sort' => 'subject', 'dir' => 'asc']));
        $this->assertSame([$b, $a], $this->ids(['sort' => 'from', 'dir' => 'asc']));
        $this->assertSame([$a, $b], $this->ids(['sort' => 'size', 'dir' => 'desc']));

        $response = $this->getJson('/api/gmail/messages?per_page=25&page=2&from=phpunit.test')->assertOk();
        $this->assertSame(['page' => 2, 'per_page' => 25, 'last_page' => 1, 'total' => 2], $response->json('meta'));
        $this->assertSame([], $response->json('data'));
    }

    public function test_bad_input_is_rejected(): void
    {
        $this->postJson('/api/gmail/messages', [])->assertJsonValidationErrors(['from', 'sent_at']);
        $this->postJson('/api/gmail/messages', $this->payload(['from' => 'a@x.test, b@x.test']))->assertJsonValidationErrorFor('from');
        $this->postJson('/api/gmail/messages', $this->payload(['to' => 'not an address']))->assertJsonValidationErrorFor('to');
        $this->getJson('/api/gmail/messages?sort=id;drop')->assertJsonValidationErrorFor('sort');
        $this->getJson('/api/gmail/messages?per_page=100000')->assertJsonValidationErrorFor('per_page');
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'subject' => 'phpunit alpha',
            'from' => 'Zed Sender <Zed@phpunit.test>',
            'to' => '"Doe, Sam" <sam@phpunit.test>, bob@phpunit.test',
            'sent_at' => '2099-03-01T00:30:00-06:00',
            'labels' => ['Inbox'],
            'body_html' => '<p>Hello &amp; welcome</p>',
        ];
    }

    private function create(array $overrides = []): array
    {
        return $this->postJson('/api/gmail/messages', $this->payload($overrides))->assertCreated()->json('data');
    }

    /** Ids of this test's own messages (all from phpunit.test) that match the filters, in order. */
    private function ids(array $query): array
    {
        return $this->getJson('/api/gmail/messages?'.http_build_query($query + ['from' => 'phpunit.test']))
            ->assertOk()->json('data.*.id');
    }
}
