<?php

namespace App\Modules\Contact\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contact\Exceptions\EmailDeliveryException;
use App\Modules\Contact\Requests\StoreContactMessageRequest;
use App\Modules\Contact\Services\CloudflareEmailClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Forwards a contact form message to the operator by email. Nothing is stored.
 */
class ApiContactMessageController extends Controller
{
    public function store(StoreContactMessageRequest $request, CloudflareEmailClient $email): JsonResponse
    {
        abort_if(blank(config('contact.recipient')), 404);

        $name = Str::squish((string) $request->string('name'));
        $sender = (string) $request->string('email');
        $sentBy = $name === '' ? $sender : "{$name} <{$sender}>";

        try {
            $email->send(
                to: (string) config('contact.recipient'),
                replyTo: $sender,
                subject: Str::limit("CurlyDots contact form: {$sentBy}", 150),
                text: implode("\n", [
                    "From: {$sentBy}",
                    'Language: '.$request->string('locale'),
                    '',
                    (string) $request->string('message'),
                ]),
            );
        } catch (EmailDeliveryException $exception) {
            report($exception);

            return response()->json(['message' => 'The message could not be sent.'], 503);
        }

        return response()->json(['message' => 'The message was sent.'], 202);
    }
}
