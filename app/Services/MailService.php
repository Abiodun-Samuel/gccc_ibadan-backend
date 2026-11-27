<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Emails through ZeptoMail's template API.
 *
 * An email meant for several people (bulk mail, leader notifications) goes to
 * each of them separately: one email per person, with only their own address
 * in "To", so nobody can see who else it went to (see sendEachSeparately()).
 */
class MailService
{
    protected $apiUrl;
    protected $apiKey;
    protected $fromAddress;
    private const POOL_SIZE = 10; // concurrent requests per pool chunk

    public function __construct()
    {
        $this->apiUrl = config('services.zeptomail.base_url');
        $this->apiKey = config('services.zeptomail.api_key');
        $this->fromAddress = config('services.zeptomail.from_address');
    }

    private function sendEmail(array $data): array
    {
        $response = Http::withHeaders($this->buildRequestHeaders())
            ->timeout(60)
            ->post($this->apiUrl, $data);

        if (!$response->successful()) {
            $this->handleApiError($response);
        }

        return $response->json();
    }

    // private function sendEmail(array $data): array
    // {
    //     $response = Http::withHeaders([
    //         'accept' => 'application/json',
    //         'authorization' => "Zoho-enczapikey {$this->apiKey}",
    //         'cache-control' => 'no-cache',
    //         'content-type' => 'application/json'
    //     ])
    //         ->timeout(60)
    //         ->post($this->apiUrl, $data);

    //     if (!$response->successful()) {
    //         $this->handleApiError($response);
    //     }

    //     return $response->json();
    // }

    private function handleApiError($response): void
    {
        $statusCode   = $response->status();
        $responseBody = $response->json();

        // Log the FULL body so we can see exactly what ZeptoMail rejected
        Log::error('ZeptoMail API error', [
            'status'   => $statusCode,
            'body'     => $responseBody,      // ← this is the key addition
        ]);

        $errorMessage = 'Email service error occurred';

        if (isset($responseBody['error']['details'][0]['message'])) {
            $errorMessage = $responseBody['error']['details'][0]['message'];
        } elseif (isset($responseBody['message'])) {
            $errorMessage = $responseBody['message'];
        } elseif (isset($responseBody['error'])) {
            $errorMessage = is_string($responseBody['error'])
                ? $responseBody['error']
                : json_encode($responseBody['error']);
        }

        $userMessage = match ($statusCode) {
            400 => "Invalid email request: {$errorMessage}",   // ← include actual message for 400s
            401 => 'Email service authentication failed.',
            403 => 'Not authorized to send emails.',
            429 => 'Too many email requests. Please try again later.',
            500, 502, 503, 504 => 'Email service is temporarily unavailable.',
            default => "Failed to send email: {$errorMessage}",
        };

        throw new \Exception($userMessage, $statusCode);
    }
    // private function handleApiError($response): void
    // {
    //     $statusCode = $response->status();
    //     $responseBody = $response->json();

    //     $errorMessage = 'Email service error occurred';

    //     if (isset($responseBody['error']['details'][0]['message'])) {
    //         $errorMessage = $responseBody['error']['details'][0]['message'];
    //     } elseif (isset($responseBody['message'])) {
    //         $errorMessage = $responseBody['message'];
    //     } elseif (isset($responseBody['error'])) {
    //         $errorMessage = is_string($responseBody['error'])
    //             ? $responseBody['error']
    //             : json_encode($responseBody['error']);
    //     }

    //     $userMessage = match ($statusCode) {
    //         400 => 'Invalid email request. Please check the email details.',
    //         401 => 'Email service authentication failed.',
    //         403 => 'Not authorized to send emails.',
    //         429 => 'Too many email requests. Please try again later.',
    //         500, 502, 503, 504 => 'Email service is temporarily unavailable.',
    //         default => "Failed to send email: {$errorMessage}",
    //     };
    //     throw new \Exception($userMessage, $statusCode);
    // }

    private function buildRecipientsArray(array $recipients): array
    {
        return array_map(fn($recipient) => [
            "email_address" => [
                "address" => $recipient['email'],
                "name" => $recipient['name'] ?? ''
            ]
        ], $recipients);
    }

    public function sendNewMessageNotificationEmail(
        array $recipients,
        string $senderName,
        array $ccRecipients = [],
        array $bccRecipients = []
    ): array {
        if (empty($recipients)) {
            throw new \Exception('No recipients provided for message notification email.');
        }

        $firstRecipient = $recipients[0];

        $data = [
            "mail_template_key" => env('MESSAGE_NOTIFICATION_TEMPLATE_ID'),
            "from" => [
                "address" => $this->fromAddress,
                "name" => "GCCC Ibadan"
            ],
            "to" => $this->buildRecipientsArray($recipients),
            "merge_info" => [
                "name" => $firstRecipient['name'] ?? '',
                "sender_name" => $senderName,
            ]
        ];

        if (!empty($ccRecipients)) {
            $data['cc'] = $this->buildRecipientsArray($ccRecipients);
        }

        if (!empty($bccRecipients)) {
            $data['bcc'] = $this->buildRecipientsArray($bccRecipients);
        }

        return $this->sendEmail($data);
    }

    /**
     * Tells leaders they've been given absent members to follow up: each
     * leader gets their own email.
     *
     * @throws \Exception when any leader couldn't be emailed (the caller rolls back)
     */
    public function sendAbsentMemberAssignmentEmail(
        array $recipients = [],
        array $ccRecipients = [],
        array $bccRecipients = []
    ): array {
        $templateId = env('assisgnment_email_template_id');

        return $this->sendToEachOrFail($recipients, fn(array $recipient) => $this->templatePayload(
            templateId: $templateId,
            recipient: $recipient,
            fromName: 'Admin from GCCC IBADAN',
            ccRecipients: $ccRecipients,
            bccRecipients: $bccRecipients,
        ));
    }

    public function sendAssignedMemberEmail(
        array $recipients = [],
        array $ccRecipients = [],
        array $bccRecipients = []
    ): array {
        $firstRecipient = $recipients[0];

        $data = [
            "mail_template_key" => env('assigned_member_email_template_id'),
            "from" => [
                "address" => $this->fromAddress,
                "name" => "Admin from GCCC IBADAN"
            ],
            "to" => $this->buildRecipientsArray($recipients),
            "merge_info" => [
                "name" => $firstRecipient['name'] ?? '',
            ]
        ];

        if (!empty($ccRecipients)) {
            $data['cc'] = $this->buildRecipientsArray($ccRecipients);
        }

        if (!empty($bccRecipients)) {
            $data['bcc'] = $this->buildRecipientsArray($bccRecipients);
        }

        return $this->sendEmail($data);
    }

    public function sendFirstTimerAssignedEmail(
        array $recipients = [],
        array $ccRecipients = [],
        array $bccRecipients = [],
        array $data = []
    ): array {
        $firstRecipient = $recipients[0];
        $first_timer_name = $data['first_timer_name'];
        $first_timer_email = $data['first_timer_email'];
        $first_timer_phone = $data['first_timer_phone'];

        $emailData = [
            "mail_template_key" => env('firstTimerAssignedTemplateId'),
            "from" => [
                "address" => $this->fromAddress,
                "name" => "Admin from GCCC IBADAN"
            ],
            "to" => $this->buildRecipientsArray($recipients),
            "merge_info" => [
                "name" => $firstRecipient['name'] ?? '',
                "first_timer_name" => $first_timer_name ?? '',
                "first_timer_email" => $first_timer_email ?? '',
                "first_timer_phone" => $first_timer_phone ?? '',
            ]
        ];

        if (!empty($ccRecipients)) {
            $emailData['cc'] = $this->buildRecipientsArray($ccRecipients);
        }

        if (!empty($bccRecipients)) {
            $emailData['bcc'] = $this->buildRecipientsArray($bccRecipients);
        }

        return $this->sendEmail($emailData);
    }

    public function sendFirstTimerWelcomeEmail(
        array $recipients,
        array $ccRecipients = [],
        array $bccRecipients = []
    ): array {
        if (empty($recipients)) {
            throw new \Exception('No recipients provided for welcome email.');
        }

        $firstRecipient = $recipients[0];

        $data = [
            "mail_template_key" => env('firsttimer_welcome_email_template_id'),
            "from" => [
                "address" => $this->fromAddress,
                "name" => "Admin from GCCC IBADAN"
            ],
            "to" => $this->buildRecipientsArray($recipients),
            "merge_info" => [
                "name" => $firstRecipient['name'] ?? '',
            ]
        ];

        if (!empty($ccRecipients)) {
            $data['cc'] = $this->buildRecipientsArray($ccRecipients);
        }

        if (!empty($bccRecipients)) {
            $data['bcc'] = $this->buildRecipientsArray($bccRecipients);
        }

        return $this->sendEmail($data);
    }

    public function sendResetPasswordEmail($resetUrl, array $recipients): array
    {
        if (empty($recipients)) {
            throw new \Exception('No recipients provided for welcome email.');
        }

        $firstRecipient = $recipients[0];

        $data = [
            "mail_template_key" => env('password_reset_email_template_id'),
            "from" => [
                "address" => $this->fromAddress,
                "name" => "Admin from GCCC IBADAN"
            ],
            "to" => $this->buildRecipientsArray($recipients),
            "merge_info" => [
                "name" => $firstRecipient['name'] ?? '',
                "email" => $firstRecipient['email'] ?? '',
                "resetUrl" => $resetUrl,
            ]
        ];

        return $this->sendEmail($data);
    }

    /**
     * A template email for several people (not used at the moment). Each
     * gets their own email, with their own `merge_info` when `$useMergeInfo`.
     *
     * @throws \Exception when there's nobody to send to, or anyone couldn't be emailed
     */
    public function sendBulkEmail(
        string $templateId,
        array $recipients = [],
        array $ccRecipients = [],
        array $bccRecipients = [],
        bool $useMergeInfo = false
    ): array {
        if (empty($recipients)) {
            throw new \Exception('No recipients provided for bulk email.');
        }

        return $this->sendToEachOrFail($recipients, fn(array $recipient) => $this->templatePayload(
            templateId: $templateId,
            recipient: $recipient,
            fromName: 'Admin from GCCC IBADAN',
            mergeInfo: $useMergeInfo && !empty($recipient['merge_info']) ? $recipient['merge_info'] : null,
            ccRecipients: $ccRecipients,
            bccRecipients: $bccRecipients,
        ));
    }

    /**
     * Tells leaders which new members they've been given: each leader gets
     * their own email.
     *
     * @throws \Exception when there's nobody to send to, or any leader couldn't be emailed (the caller rolls back)
     */
    public function sendNewMembersAssignedMail(
        array $recipients = [],
        array $ccRecipients = [],
        array $bccRecipients = []
    ): array {
        if (empty($recipients)) {
            throw new \Exception('No recipients provided for bulk email.');
        }

        $templateId = env('ASSIGNED_MEMBERS_TEMPLATE_ID');

        return $this->sendToEachOrFail($recipients, fn(array $recipient) => $this->templatePayload(
            templateId: $templateId,
            recipient: $recipient,
            fromName: 'Admin from GCCC IBADAN',
            ccRecipients: $ccRecipients,
            bccRecipients: $bccRecipients,
        ));
    }

    /**
     * Bulk mail from the admin page: each recipient gets their own email, so
     * nobody sees anyone else's address. With `$useMergeInfo`, each email's
     * `merge_info` carries that recipient's name. Anyone cc'd or bcc'd is
     * copied on every email, as before.
     *
     * One person's email failing doesn't stop the rest: the reply says how
     * many were sent and who couldn't be emailed, and why.
     *
     * @param array<int, array{email: string, name?: string}> $recipients
     * @return array{sent: int, failed: array<int, array{email: string, error: string}>}
     */
    public function sendTemplateBatch(
        string $templateId,
        array  $recipients,
        array  $ccRecipients  = [],
        array  $bccRecipients = [],
        bool   $useMergeInfo  = false
    ): array {
        if (empty($recipients)) {
            throw new \InvalidArgumentException('Recipients array cannot be empty.');
        }

        $result = $this->sendEachSeparately($recipients, fn(array $recipient) => $this->templatePayload(
            templateId: $templateId,
            recipient: $recipient,
            fromName: 'GCCC IBADAN',
            mergeInfo: $useMergeInfo ? ['name' => $recipient['name'] ?? ''] : null,
            ccRecipients: $ccRecipients,
            bccRecipients: $bccRecipients,
        ));

        if (!empty($result['failed'])) {
            Log::error('Bulk email: some recipients failed', [
                'template_id'    => $templateId,
                'total'          => count($recipients),
                'failed'         => count($result['failed']),
                'failed_details' => $result['failed'],
            ]);
        }

        return ['sent' => count($result['sent']), 'failed' => $result['failed']];
    }

    /**
     * Sends the same email to each recipient on their own: one email (one API
     * request) per person, with only their address in "To", so nobody can see
     * who else it went to. `$build($recipient)` makes each request's body.
     * Requests go POOL_SIZE at a time, so a long list doesn't wait on one
     * request after another.
     *
     * @param array<int, array{email: string, name?: string}> $recipients
     * @param callable(array): array $build
     * @return array{sent: array<int, mixed>, failed: array<int, array{email: string, error: string}>}
     *     each sent email's API reply, and who couldn't be emailed and why
     */
    private function sendEachSeparately(array $recipients, callable $build): array
    {
        $sent    = [];
        $failed  = [];
        $headers = $this->buildRequestHeaders();

        foreach (array_chunk($recipients, self::POOL_SIZE) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $build, $headers) {
                foreach ($chunk as $index => $recipient) {
                    $pool->as((string) $index)
                        ->withHeaders($headers)
                        ->timeout(60)
                        ->post($this->apiUrl, $build($recipient));
                }
            });

            foreach ($chunk as $index => $recipient) {
                $response = $responses[(string) $index] ?? null;

                // A pool answer is a Response, or the exception that stopped the request.
                if (!$response instanceof Response) {
                    $failed[] = [
                        'email' => $recipient['email'],
                        'error' => 'Connection failed: ' . ($response instanceof \Throwable ? $response->getMessage() : 'no response'),
                    ];
                    continue;
                }

                if (!$response->successful()) {
                    $failed[] = [
                        'email' => $recipient['email'],
                        'error' => $this->extractApiErrorMessage($response),
                    ];
                    continue;
                }

                $sent[] = $response->json();
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * sendEachSeparately(), for emails that must reach everyone: when anyone
     * couldn't be emailed it throws, as a single failed request did before
     * these went to each person separately.
     *
     * @throws \Exception
     */
    private function sendToEachOrFail(array $recipients, callable $build): array
    {
        $result = $this->sendEachSeparately($recipients, $build);

        if (!empty($result['failed'])) {
            Log::error('Email: some recipients failed', [
                'total'          => count($recipients),
                'failed'         => count($result['failed']),
                'failed_details' => $result['failed'],
            ]);

            throw new \Exception(sprintf(
                'Couldn’t email %d of %d people: %s',
                count($result['failed']),
                count($recipients),
                $result['failed'][0]['error'],
            ));
        }

        return $result['sent'];
    }

    /** A template email to one recipient (only them in "To"), copying anyone cc'd or bcc'd. */
    private function templatePayload(
        ?string $templateId,
        array   $recipient,
        string  $fromName,
        ?array  $mergeInfo     = null,
        array   $ccRecipients  = [],
        array   $bccRecipients = []
    ): array {
        $payload = [
            'mail_template_key' => $templateId,
            'from' => [
                'address' => $this->fromAddress,
                'name'    => $fromName,
            ],
            'to' => $this->buildRecipientsArray([$recipient]),
        ];

        if ($mergeInfo !== null) {
            $payload['merge_info'] = $mergeInfo;
        }

        if (!empty($ccRecipients)) {
            $payload['cc'] = $this->buildRecipientsArray($ccRecipients);
        }

        if (!empty($bccRecipients)) {
            $payload['bcc'] = $this->buildRecipientsArray($bccRecipients);
        }

        return $payload;
    }

    /**
     * Extracted so both sendEmail() and the pool path share the same headers.
     */
    private function buildRequestHeaders(): array
    {
        return [
            'accept'        => 'application/json',
            'authorization' => "Zoho-enczapikey {$this->apiKey}",
            'cache-control' => 'no-cache',
            'content-type'  => 'application/json',
        ];
    }

    /**
     * Extracted from handleApiError() so pool responses can use it too
     * without throwing — the pool loop decides whether to throw.
     */
    private function extractApiErrorMessage($response): string
    {
        $body = $response->json();

        if (isset($body['error']['details'][0]['message'])) {
            return $body['error']['details'][0]['message'];
        }

        if (isset($body['message'])) {
            return $body['message'];
        }

        if (isset($body['error'])) {
            return is_string($body['error']) ? $body['error'] : json_encode($body['error']);
        }

        return 'Unknown error';
    }
}