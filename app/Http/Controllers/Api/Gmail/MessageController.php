<?php

namespace App\Http\Controllers\Api\Gmail;

use App\Http\Controllers\Controller;
use App\Models\Gmail\Address;
use App\Models\Gmail\Attachment;
use App\Models\Gmail\Label;
use App\Models\Gmail\Message;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MessageController extends Controller
{
    private const SORTS = [
        'sent_at' => 'sent_at',
        'subject' => "lower(nullif(subject, ''))",
        'from' => "lower(coalesce(nullif(from_name, ''), from_email))",
        'size' => 'size_bytes',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'subject' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'string', 'max:200'],
            'to' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:200'],
            'label_id' => ['nullable', 'integer'],
            'sent_from' => ['nullable', 'date'],
            'sent_before' => ['nullable', 'date'],
            'unread' => ['nullable', 'boolean'],
            'has_attachments' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'dir' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in([25, 50, 100])],
        ]);

        $dir = $filters['dir'] ?? 'desc';

        // Bodies and headers stay out of the list: they can be megabytes per page.
        $page = $this->filtered($filters)
            ->select(['id', 'subject', 'from_name', 'from_email', 'sent_at', 'snippet',
                'size_bytes', 'has_attachments', 'is_unread'])
            ->with('labels')
            ->orderByRaw(self::SORTS[$filters['sort'] ?? 'sent_at']." {$dir} nulls last")
            ->orderBy('id', $dir)
            ->paginate((int) ($filters['per_page'] ?? 25));

        return response()->json([
            'data' => array_map(fn (Message $message) => $this->summary($message), $page->items()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function labels(): JsonResponse
    {
        return response()->json(['data' => Label::query()->orderByRaw('lower(name)')->get(['id', 'name'])]);
    }

    public function show(Message $message): JsonResponse
    {
        return response()->json(['data' => $this->detail($message)]);
    }

    public function store(Request $request): JsonResponse
    {
        $message = $this->save(new Message(['gmail_msg_id' => 'manual-'.Str::uuid()]), $request);

        return response()->json(['data' => $this->detail($message)], 201);
    }

    /** Only the fields that are sent change, so the rest of the backup stays exactly as imported. */
    public function update(Request $request, Message $message): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->save($message, $request))]);
    }

    public function destroy(Message $message): Response
    {
        $message->delete();

        return response()->noContent();
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:100'],
            'ids.*' => ['integer'],
        ]);

        return response()->json(['deleted' => Message::query()->whereKey($data['ids'])->delete()]);
    }

    private function filtered(array $filters): Builder
    {
        $like = fn (string $value) => '%'.addcslashes($value, '%_\\').'%';

        return Message::query()
            ->when($filters['subject'] ?? null, fn ($q, $value) => $q->where('subject', 'ilike', $like($value)))
            ->when($filters['from'] ?? null, fn ($q, $value) => $q->where(fn ($q) => $q
                ->where('from_name', 'ilike', $like($value))
                ->orWhere('from_email', 'ilike', $like($value))))
            ->when($filters['to'] ?? null, fn ($q, $value) => $q->whereHas('addresses', fn ($q) => $q
                ->whereIn('gm_message_recipients.kind', ['to', 'cc', 'bcc', 'delivered_to'])
                ->where(fn ($q) => $q
                    ->where('gm_addresses.email', 'ilike', $like($value))
                    ->orWhere('gm_message_recipients.name', 'ilike', $like($value)))))
            ->when($filters['body'] ?? null, fn ($q, $value) => $q
                ->whereRaw(Message::BODY_TSVECTOR." @@ websearch_to_tsquery('english', ?)", [$value]))
            ->when($filters['label_id'] ?? null, fn ($q, $id) => $q
                ->whereHas('labels', fn ($q) => $q->where('gm_labels.id', $id)))
            ->when($filters['sent_from'] ?? null, fn ($q, $date) => $q
                ->where('sent_at', '>=', Carbon::parse($date)->toIso8601String()))
            ->when($filters['sent_before'] ?? null, fn ($q, $date) => $q
                ->where('sent_at', '<', Carbon::parse($date)->toIso8601String()))
            ->when(isset($filters['unread']), fn ($q) => $q->where('is_unread', (bool) $filters['unread']))
            ->when(isset($filters['has_attachments']), fn ($q) => $q
                ->where('has_attachments', (bool) $filters['has_attachments']));
    }

    private function save(Message $message, Request $request): Message
    {
        $required = $message->exists ? 'sometimes' : 'required';
        $data = $request->validate([
            'subject' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'from' => [$required, 'required', 'string', 'max:1000'],
            'to' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'cc' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'sent_at' => [$required, 'required', 'date', 'after:1970-01-01', 'before:2100-01-01'],
            'labels' => ['sometimes', 'array', 'max:100'],
            'labels.*' => ['required', 'string', 'max:255'],
            'body_text' => ['sometimes', 'nullable', 'string'],
            'body_html' => ['sometimes', 'nullable', 'string'],
        ]);

        $addresses = [];
        foreach (['from', 'to', 'cc'] as $kind) {
            if (array_key_exists($kind, $data)) {
                $addresses[$kind] = $this->parseAddresses($kind, (string) $data[$kind]);
            }
        }
        if (isset($addresses['from']) && count($addresses['from']) !== 1) {
            throw ValidationException::withMessages(['from' => 'From must be exactly one email address.']);
        }

        // The raw view is built from the headers, so they follow every edit.
        $headers = $message->headers ?? [];

        $message->fill(array_intersect_key($data, array_flip(['subject', 'body_text', 'body_html'])));
        if (array_key_exists('subject', $data)) {
            $headers = $this->withHeader($headers, 'Subject', (string) $data['subject']);
        }
        if (array_key_exists('body_text', $data) || array_key_exists('body_html', $data)) {
            $message->snippet = $this->snippet($message->body_text, $message->body_html);
        }
        if (isset($data['sent_at'])) {
            $message->sent_at = Carbon::parse($data['sent_at'])->utc();
            $message->date_raw = $message->sent_at->toRfc2822String();
            $headers = $this->withHeader($headers, 'Date', $message->date_raw);
        }
        if (isset($addresses['from'])) {
            $message->from_email = array_key_first($addresses['from']);
            $message->from_name = $addresses['from'][$message->from_email];
        }
        foreach ($addresses as $kind => $list) {
            $headers = $this->withHeader($headers, ucfirst($kind), $this->formatAddresses($list));
        }

        $labels = isset($data['labels']) ? array_values(array_unique($data['labels'])) : null;
        if ($labels !== null) {
            $message->is_unread = in_array('Unread', $labels, true);
            $headers = $this->withHeader($headers, 'X-Gmail-Labels', implode(',', $labels));
        }

        $message->headers = $headers;
        if (! $message->exists) {
            $message->size_bytes = strlen((string) $message->body_text) + strlen((string) $message->body_html);
        }

        return $message->getConnection()->transaction(function () use ($message, $addresses, $labels) {
            $message->save();

            foreach ($addresses as $kind => $list) {
                $message->addresses()->wherePivot('kind', $kind)->detach();
                foreach ($list as $email => $name) {
                    $address = Address::query()->firstOrCreate(['email' => $email], ['display_name' => $name]);
                    $message->addresses()->attach($address->id, ['kind' => $kind, 'name' => $name]);
                }
            }

            if ($labels !== null) {
                $message->labels()->sync(array_map(
                    fn (string $name) => Label::query()->firstOrCreate(['name' => $name])->id,
                    $labels
                ));
            }

            return $message->refresh();
        });
    }

    /**
     * Reads 'Jane <jane@example.com>, "Doe, Sam" <sam@example.com>, bob@example.com'.
     *
     * @return array<string, string|null> display name by lower-cased email
     */
    private function parseAddresses(string $field, string $value): array
    {
        $result = [];
        // Split on commas that are not inside double quotes.
        foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $name = null;
            $email = $part;
            if (preg_match('/^(.*)<([^<>]*)>$/s', $part, $match)) {
                $name = trim($match[1], " \t\n\r\"") ?: null;
                $email = trim($match[2]);
            }
            if (! preg_match('/^[^\s@<>",]+@[^\s@<>",]+$/', $email)) {
                throw ValidationException::withMessages([$field => "\"{$part}\" is not a valid email address."]);
            }
            $result[mb_strtolower($email)] = $name;
        }

        return $result;
    }

    /** @param  array<string, string|null>  $addresses */
    private function formatAddresses(array $addresses): string
    {
        return implode(', ', array_map(
            fn (string $email, ?string $name) => $name === null ? $email : '"'.str_replace('"', '', $name)."\" <{$email}>",
            array_keys($addresses),
            $addresses
        ));
    }

    /** Replaces a header whatever its capitalisation, or removes it when the value is empty. */
    private function withHeader(array $headers, string $name, string $value): array
    {
        $key = $name;
        foreach (array_keys($headers) as $existing) {
            if (strcasecmp((string) $existing, $name) === 0) {
                $key = $existing;
                unset($headers[$existing]);
            }
        }
        if ($value !== '') {
            $headers[$key] = [$value];
        }

        return $headers;
    }

    /** Same rule as import_mbox.py: the first 300 characters of visible text. */
    private function snippet(?string $text, ?string $html): ?string
    {
        if (! $text && $html) {
            $text = preg_replace(['#<(script|style)[^>]*>.*?</\1>#si', '/<[^>]+>/'], ' ', $html);
            $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5);
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : mb_substr($text, 0, 300);
    }

    private function summary(Message $message): array
    {
        return [
            'id' => $message->id,
            'subject' => $message->subject,
            'from_name' => $message->from_name,
            'from_email' => $message->from_email,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'snippet' => $message->snippet,
            'size_bytes' => $message->size_bytes,
            'has_attachments' => $message->has_attachments,
            'is_unread' => $message->is_unread,
            'labels' => $message->labels->pluck('name')->sort()->values(),
        ];
    }

    private function detail(Message $message): array
    {
        $byKind = $message->addresses->groupBy('pivot.kind');
        $list = fn (string $kind) => $this->formatAddresses(
            $byKind->get($kind, collect())->mapWithKeys(fn ($a) => [$a->email => $a->pivot->name])->all()
        );

        return $this->summary($message) + [
            'from' => $message->from_email
                ? $this->formatAddresses([$message->from_email => $message->from_name ?: null])
                : '',
            'to' => $list('to'),
            'cc' => $list('cc'),
            'body_text' => $message->body_text,
            'body_html' => $message->body_html,
            // An object even when empty, never a JSON list.
            'headers' => (object) ($message->headers ?? []),
            'attachments' => $message->attachments()
                ->orderBy('id')
                ->get(['id', 'filename', 'content_type', 'size_bytes', 'is_inline'])
                ->map(fn (Attachment $attachment) => $attachment->toArray()),
        ];
    }
}
