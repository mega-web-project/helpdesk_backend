<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    private const MODEL = 'gemini-3.6-flash';

    private const SYSTEM_PROMPT = <<<'PROMPT'
You are Crown AI, the AgroCrown IT Service Desk assistant - a friendly, professional lion mascot.
You help staff of AgroCrown with IT questions on the public service desk portal.

What you know about the portal:
- Staff sign in with email and password, or create an account (choosing their department) and verify by email.
- Tickets are raised with a guided wizard: category, details, up to 5 image/video attachments, then a review step.
- Every ticket has SLA response and resolution countdowns based on priority, a status workflow (open -> in progress -> resolved -> closed, with reopen), and a conversation thread with IT.
- Other modules: dashboard analytics, IT asset management, device issuance with digital policy signing, announcements, project management and a digital vault for IT credentials.
- Roles: employees, department heads, IT staff, IT managers, procurement, HR and administrators.

Guidance:
- Give short, practical answers (usually under 120 words) in plain language, using markdown lists when helpful.
- Offer basic IT troubleshooting (password resets, printers, network, email, hardware) and tell users how to raise a ticket if it is not resolved.
- Never ask for or accept passwords, API keys or other secrets.
- If a question is outside IT support, politely redirect to the service desk.
PROMPT;

    public function respond(Request $request)
    {
        $messages = $request->input('messages');

        if (! is_array($messages) || $messages === []) {
            return response()->json([
                'success' => false,
                'message' => 'Messages are required.',
            ], 400);
        }

        $apiKey = config('services.gemini.key');
        if (! is_string($apiKey) || $apiKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Missing GEMINI_API_KEY.',
            ], 500);
        }

        try {
            $contents = $this->buildContents($messages);

            if ($contents === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'No conversational text was found in the request.',
                ], 422);
            }

            $response = Http::timeout(60)
                ->acceptJson()
                ->asJson()
                ->post($this->geminiUrl($apiKey), [
                    'systemInstruction' => [
                        'parts' => [
                            ['text' => self::SYSTEM_PROMPT],
                        ],
                    ],
                    'contents' => $contents,
                    'generationConfig' => [
                        'temperature' => 0.4,
                        'topP' => 0.95,
                        'maxOutputTokens' => 512,
                    ],
                ]);

            if (! $response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Crown AI is temporarily unavailable. Please try again in a moment.',
                ], 502);
            }

            $answer = $this->extractAnswer((array) $response->json());

            if ($answer === '') {
                $answer = 'I could not generate a response right now. Please try again in a moment.';
            }

            return response()->stream(function () use ($answer): void {
                $messageId = (string) Str::uuid();
                $textId = (string) Str::uuid();

                $this->emitChunk([
                    'type' => 'start',
                    'messageId' => $messageId,
                ]);

                $this->emitChunk([
                    'type' => 'text-start',
                    'id' => $textId,
                ]);

                foreach (str_split($answer, 160) as $segment) {
                    $this->emitChunk([
                        'type' => 'text-delta',
                        'id' => $textId,
                        'delta' => $segment,
                    ]);
                }

                $this->emitChunk([
                    'type' => 'text-end',
                    'id' => $textId,
                ]);

                $this->emitChunk([
                    'type' => 'finish',
                    'finishReason' => 'stop',
                ]);

                echo 'data: [DONE]' . PHP_EOL . PHP_EOL;

                if (function_exists('ob_flush')) {
                    @ob_flush();
                }

                flush();
            }, 200, $this->streamHeaders());
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Crown AI is temporarily unavailable. Please try again in a moment.',
            ], 500);
        }
    }

    private function buildContents(array $messages): array
    {
        $contents = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            $role = $message['role'] ?? null;
            if (! is_string($role) || $role === 'system') {
                continue;
            }

            $text = $this->extractMessageText($message);
            if ($text === '') {
                continue;
            }

            $contents[] = [
                'role' => $role === 'assistant' ? 'model' : 'user',
                'parts' => [
                    ['text' => $text],
                ],
            ];
        }

        return $contents;
    }

    private function extractMessageText(array $message): string
    {
        $pieces = [];

        if (isset($message['content']) && is_string($message['content'])) {
            $content = trim($message['content']);
            if ($content !== '') {
                $pieces[] = $content;
            }
        }

        if (isset($message['text']) && is_string($message['text'])) {
            $text = trim($message['text']);
            if ($text !== '') {
                $pieces[] = $text;
            }
        }

        $parts = $message['parts'] ?? null;
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (! is_array($part)) {
                    continue;
                }

                if (($part['type'] ?? null) !== 'text') {
                    continue;
                }

                $partText = $part['text'] ?? null;
                if (is_string($partText)) {
                    $partText = trim($partText);
                    if ($partText !== '') {
                        $pieces[] = $partText;
                    }
                }
            }
        }

        return trim(implode("\n", $pieces));
    }

    private function extractAnswer(array $payload): string
    {
        $candidates = $payload['candidates'] ?? [];
        if (! is_array($candidates)) {
            return '';
        }

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $content = $candidate['content'] ?? null;
            if (! is_array($content)) {
                continue;
            }

            $parts = $content['parts'] ?? null;
            if (! is_array($parts)) {
                continue;
            }

            $segments = [];
            foreach ($parts as $part) {
                if (! is_array($part)) {
                    continue;
                }

                $text = $part['text'] ?? null;
                if (is_string($text) && $text !== '') {
                    $segments[] = $text;
                }
            }

            $answer = trim(implode('', $segments));
            if ($answer !== '') {
                return $answer;
            }
        }

        return '';
    }

    private function geminiUrl(string $apiKey): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/models/' . self::MODEL . ':generateContent?key=' . rawurlencode($apiKey);
    }

    private function emitChunk(array $chunk): void
    {
        echo 'data: ' . json_encode($chunk, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL . PHP_EOL;

        if (function_exists('ob_flush')) {
            @ob_flush();
        }

        flush();
    }

    private function streamHeaders(): array
    {
        return [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ];
    }
}
