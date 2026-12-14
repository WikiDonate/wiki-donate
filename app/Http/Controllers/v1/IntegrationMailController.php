<?php

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Mail\IntegrationMail;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use OpenApi\Spec as OA;

class IntegrationMailController extends Controller
{
    /**
     * Queue an email from a domain-allowlisted third-party page.
     *
     * The recipient is locked to the resolved project: request input can choose
     * only subject/body/reply_to, never the destination address.
     */
    #[OA\Operation\Post(
        path: '/api/v1/integrations/mail/send',
        summary: 'Send an email from a domain-allowlisted third-party page',
        description: 'Resolves the project by matching the request Origin (or Referer) host against the allowlisted mail_integration_projects domains. The recipient is locked to the matched project; any to/domain/project_id in the request body is ignored.',
        tags: ['Integrations'],
        parameters: [
            new OA\Parameter\Header(
                name: 'Origin',
                required: true,
                description: 'Browser-set origin of the calling page; host must match a configured project domain.',
                schema: new OA\Schema(type: 'string', example: 'https://theoriacenter.org')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                type: 'object',
                required: ['subject', 'body'],
                properties: [
                    'subject' => new OA\Schema(type: 'string', maxLength: 255, example: 'Contact request'),
                    'body' => new OA\Schema(type: 'string', maxLength: 20000, example: 'Hello from the site'),
                    'reply_to' => new OA\Schema(type: 'string', format: 'email', example: 'visitor@example.com'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 202,
                description: 'Email queued successfully',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        'success' => new OA\Schema(type: 'boolean', example: true),
                        'message' => new OA\Schema(type: 'string', example: 'Email queued successfully.'),
                    ]
                )
            ),
            new OA\Response(
                response: 403,
                description: 'Origin not allowed or no matching active project',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        'success' => new OA\Schema(type: 'boolean', example: false),
                        'message' => new OA\Schema(type: 'string', example: 'Forbidden'),
                        'errors' => new OA\Schema(
                            type: 'array',
                            items: new OA\Schema(type: 'string', example: 'Origin not allowed.')
                        ),
                    ]
                )
            ),
            new OA\Response(
                response: 417,
                description: 'Failed to queue email',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        'success' => new OA\Schema(type: 'boolean', example: false),
                        'message' => new OA\Schema(type: 'string', example: 'Failed to queue email.'),
                        'errors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
                    ]
                )
            ),
            new OA\Response(
                response: 422,
                description: 'Validation Error',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        'success' => new OA\Schema(type: 'boolean', example: false),
                        'message' => new OA\Schema(type: 'string', example: 'Validation Error'),
                        'errors' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string')),
                    ]
                )
            ),
            new OA\Response(
                response: 429,
                description: 'Rate limit exceeded (5 requests/minute per project and IP)',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        'message' => new OA\Schema(type: 'string', example: 'Too Many Attempts.'),
                    ]
                )
            ),
        ]
    )]
    public function send(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:20000'],
            'reply_to' => ['nullable', 'email:rfc', 'max:255', 'not_regex:/[\r\n]/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation Error',
                'errors' => $validator->errors()->all(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data = $validator->validated();
        $project = $request->attributes->get('mail_integration_project');
        $recipient = $project->recipient;

        try {
            Mail::mailer('failover')
                ->to($recipient)
                ->queue(new IntegrationMail(
                    emailSubject: $data['subject'],
                    emailBody: $data['body'],
                    replyToEmail: $data['reply_to'] ?? null,
                ));
        } catch (Exception $e) {
            Log::error('Integration mail failed to queue', [
                'project' => $project->name,
                'recipient' => $recipient,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to queue email.',
                'errors' => [$this->apiErrorMessage($e)],
            ], Response::HTTP_EXPECTATION_FAILED);
        }

        Log::info('Integration mail queued', [
            'project' => $project->name,
            'recipient' => $recipient,
            'subject' => $data['subject'],
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Email queued successfully.',
        ], Response::HTTP_ACCEPTED);
    }
}
