<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Enums\DemoRequestStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreDemoRequestRequest;
use App\Models\DemoRequest;
use App\Notifications\DemoRequestReceived;
use App\Support\Http\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;

class DemoRequestController extends Controller
{
    private const THANKS = 'Gracias. Nos pondremos en contacto contigo muy pronto.';

    public function store(StoreDemoRequestRequest $request): JsonResponse
    {
        if (filled($request->input('website'))) {
            return response()->json(['data' => ['message' => self::THANKS]], 201);
        }

        $demo = new DemoRequest($request->safe()->except(['privacy_accepted', 'website', 'captcha_token']));
        $demo->status = DemoRequestStatus::New;
        $demo->privacy_accepted_at = now();
        $demo->ip = ClientIp::for($request);
        $demo->save();

        $notifyTo = config('gesfar.app.demo_notify_email');
        if (is_string($notifyTo) && $notifyTo !== '') {
            Notification::route('mail', $notifyTo)->notify(new DemoRequestReceived($demo));
        }

        return response()->json(['data' => ['message' => self::THANKS]], 201);
    }
}
