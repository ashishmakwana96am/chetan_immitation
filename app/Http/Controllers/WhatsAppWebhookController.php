<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    public function handle(Request $request)
    {
        if ($request->isMethod('get')) {
            return $this->verifyWebhook($request);
        }

        return $this->processEvent($request);
    }

    private function verifyWebhook(Request $request)
    {
        $mode = $request->input('hub_mode') ?? $request->input('hub.mode');
        $verifyToken = $request->input('hub_verify_token') ?? $request->input('hub.verify_token');
        $challenge = $request->input('hub_challenge') ?? $request->input('hub.challenge');

        $expectedToken = config('services.whatsapp.webhook_verify_token', env('WHATSAPP_CLOUD_WEBHOOK_VERIFY_TOKEN', 'chetan_immitation_wa_webhook_token'));

        if ($mode === 'subscribe' && !empty($verifyToken) && $verifyToken === $expectedToken) {
            Log::channel('whatsapp')->info('WhatsApp Webhook verified successfully.');
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::channel('whatsapp')->warning('WhatsApp Webhook verification failed.', [
            'mode' => $mode,
            'received_token' => $verifyToken,
        ]);

        return response('Forbidden', 403);
    }

    private function processEvent(Request $request)
    {
        $payload = $request->all();
        Log::channel('whatsapp')->info('WhatsApp Webhook event received:', $payload);

        $entries = $request->input('entry', []);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                $changes = $entry['changes'] ?? [];
                if (!is_array($changes)) {
                    continue;
                }

                foreach ($changes as $change) {
                    $value = $change['value'] ?? [];
                    if (!is_array($value)) {
                        continue;
                    }

                    $statuses = $value['statuses'] ?? [];
                    if (is_array($statuses)) {
                        foreach ($statuses as $status) {
                            $messageId = $status['id'] ?? null;
                            $statusName = $status['status'] ?? null;
                            $recipientId = $status['recipient_id'] ?? null;
                            $errors = $status['errors'] ?? null;

                            if ($statusName === 'failed' || !empty($errors)) {
                                $errorReasons = [];
                                if (is_array($errors)) {
                                    foreach ($errors as $err) {
                                        $code = $err['code'] ?? 'Unknown';
                                        $title = $err['title'] ?? ($err['message'] ?? 'Error');
                                        $details = $err['error_data']['details'] ?? ($err['message'] ?? '');
                                        $errorReasons[] = "Code {$code} ({$title}: {$details})";
                                    }
                                }
                                $reasonStr = !empty($errorReasons) ? implode(', ', $errorReasons) : 'No error details provided by Meta';

                                Log::channel('whatsapp')->error("WhatsApp message delivery FAILED for [{$messageId}] to [{$recipientId}]. Reason: {$reasonStr}", [
                                    'status' => $status,
                                    'errors' => $errors,
                                ]);
                            } else {
                                Log::channel('whatsapp')->info("WhatsApp delivery status: [{$statusName}] for message [{$messageId}] to [{$recipientId}]", [
                                    'status' => $status,
                                ]);
                            }
                        }
                    }

                    $messages = $value['messages'] ?? [];
                    if (is_array($messages)) {
                        foreach ($messages as $message) {
                            $from = $message['from'] ?? null;
                            $type = $message['type'] ?? null;
                            $text = $message['text']['body'] ?? null;

                            Log::channel('whatsapp')->info("WhatsApp incoming message from [{$from}] type [{$type}]: {$text}", [
                                'message' => $message,
                            ]);
                        }
                    }
                }
            }
        }

        return response()->json(['status' => 'success'], 200);
    }
}
