<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppCloudService
{
    public function sendSalesInvoice(Order $sale, string $pdfFilePath): array
    {
        try {
            if (!file_exists($pdfFilePath) || !is_readable($pdfFilePath)) {
                Log::channel('whatsapp')->error("WhatsApp invoice PDF not found at: {$pdfFilePath}");
                return [
                    'success' => false,
                    'message' => 'Invoice PDF file not found.',
                ];
            }

            $token = config('services.whatsapp.access_token');
            $phoneNumberId = config('services.whatsapp.phone_number_id');
            $apiVersion = config('services.whatsapp.api_version', 'v25.0');
            $templateName = config('services.whatsapp.sales_invoice_template', 'sales_invoice');
            $templateLanguage = config('services.whatsapp.template_language', 'en');

            if (empty($token) || empty($phoneNumberId)) {
                Log::channel('whatsapp')->warning('WhatsApp Cloud credentials (token or phone_number_id) are not configured.');
                return [
                    'success' => false,
                    'message' => 'WhatsApp Cloud credentials not configured in .env',
                ];
            }

            $sale->loadMissing(['customer.phones', 'customerAddress']);

            $rawPhone = $sale->customer?->phone ?? $sale->customerAddress?->phone ?? null;
            if (empty($rawPhone)) {
                Log::channel('whatsapp')->warning("WhatsApp send skipped: No customer phone found for order {$sale->order_no}");
                return [
                    'success' => false,
                    'message' => 'No customer phone number found.',
                ];
            }

            $digits = preg_replace('/[^0-9]/', '', (string)$rawPhone);
            if (strlen($digits) === 10) {
                $recipientPhone = '91' . $digits;
            } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                $recipientPhone = '91' . substr($digits, 1);
            } else {
                $recipientPhone = $digits;
            }

            if (empty($recipientPhone) || strlen($recipientPhone) < 10) {
                Log::channel('whatsapp')->warning("WhatsApp send skipped: Invalid phone number '{$rawPhone}' for order {$sale->order_no}");
                return [
                    'success' => false,
                    'message' => 'Invalid customer phone number.',
                ];
            }

            $customerName = trim((string)($sale->customer?->name ?? $sale->customerAddress?->name ?? ''));
            if ($customerName === '') {
                $customerName = 'Customer';
            }

            $amount = (float)($sale->final_amount ?? $sale->total_amount ?? 0);
            $amountText = (round($amount) == $amount) ? (string)round($amount) : number_format($amount, 2, '.', '');

            $documentFileName = 'Invoice.pdf';

            $mediaUploadUrl = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/media";
            $mediaResponse = Http::withToken($token)
                ->attach('file', file_get_contents($pdfFilePath), $documentFileName, [
                    'Content-Type' => 'application/pdf',
                ])
                ->post($mediaUploadUrl, [
                    'messaging_product' => 'whatsapp',
                    'type' => 'application/pdf',
                ]);

            if (!$mediaResponse->successful()) {
                $errJson = $mediaResponse->json('error');
                $errDetail = $errJson['message'] ?? $mediaResponse->body();
                Log::channel('whatsapp')->error("WhatsApp media upload failed for order {$sale->order_no}: {$errDetail}", [
                    'response' => $mediaResponse->json() ?? $mediaResponse->body(),
                ]);
                return [
                    'success' => false,
                    'message' => 'WhatsApp media upload failed: ' . $errDetail,
                ];
            }

            $mediaId = $mediaResponse->json('id');
            if (empty($mediaId)) {
                Log::channel('whatsapp')->error("WhatsApp media upload returned empty id for order {$sale->order_no}: " . $mediaResponse->body());
                return [
                    'success' => false,
                    'message' => 'WhatsApp media ID missing from upload response.',
                ];
            }

            $messagesUrl = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/messages";
            $messagePayload = [
                'messaging_product' => 'whatsapp',
                'to' => $recipientPhone,
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => $templateLanguage,
                    ],
                    'components' => [
                        [
                            'type' => 'header',
                            'parameters' => [
                                [
                                    'type' => 'document',
                                    'document' => [
                                        'id' => (string)$mediaId,
                                        'filename' => $documentFileName,
                                    ],
                                ],
                            ],
                        ],
                        [
                            'type' => 'body',
                            'parameters' => [
                                [
                                    'type' => 'text',
                                    'text' => $customerName,
                                ],
                                [
                                    'type' => 'text',
                                    'text' => $amountText,
                                ],
                            ],
                        ],
                    ],
                ],
            ];

            Log::channel('whatsapp')->info("Calling Meta WhatsApp Messages API for order {$sale->order_no}", [
                'url' => $messagesUrl,
                'payload' => $messagePayload,
            ]);

            $messageResponse = Http::withToken($token)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                ])
                ->post($messagesUrl, $messagePayload);

            $responseBody = $messageResponse->json() ?? $messageResponse->body();
            Log::channel('whatsapp')->info("Meta WhatsApp API response for order {$sale->order_no}", [
                'url' => $messagesUrl,
                'status_code' => $messageResponse->status(),
                'response' => $responseBody,
            ]);

            if (!$messageResponse->successful()) {
                $errJson = $messageResponse->json('error');
                $errCode = $errJson['code'] ?? null;
                $errMsg = $errJson['message'] ?? $messageResponse->body();
                $errUserTitle = $errJson['error_user_title'] ?? null;
                $errUserMsg = $errJson['error_user_msg'] ?? null;
                $detailStr = "Code: {$errCode}, Message: {$errMsg}";
                if ($errUserTitle || $errUserMsg) {
                    $detailStr .= " ({$errUserTitle}: {$errUserMsg})";
                }

                Log::channel('whatsapp')->error("WhatsApp message send failed for order {$sale->order_no}: {$detailStr}", [
                    'url' => $messagesUrl,
                    'response' => $responseBody,
                ]);
                return [
                    'success' => false,
                    'message' => 'WhatsApp message send failed: ' . $detailStr,
                ];
            }

            $messageId = $messageResponse->json('messages.0.id');
            $messageStatus = $messageResponse->json('messages.0.message_status');
            Log::channel('whatsapp')->info("WhatsApp invoice sent successfully for order {$sale->order_no}", [
                'url' => $messagesUrl,
                'recipient' => $recipientPhone,
                'media_id' => $mediaId,
                'message_id' => $messageId,
                'message_status' => $messageStatus,
            ]);

            return [
                'success' => true,
                'media_id' => $mediaId,
                'message_id' => $messageId,
                'message_status' => $messageStatus,
                'response' => $responseBody,
            ];
        } catch (\Throwable $e) {
            Log::channel('whatsapp')->error("WhatsAppCloudService exception for order {$sale->order_no}: " . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}
