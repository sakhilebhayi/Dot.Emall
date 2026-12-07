<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works on the seller desk, their companies and roles follow InfoDot within about a minute,
 * instead of only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the route is one of the seller desk's (DESK), the request has the
 * browser session, carries no bearer token, someone is signed in with that session and their account is linked to
 * InfoDot.
 *
 * Dot.Emall is a shop first. Its company check (EnsureCompanyEntitled) sits on every signed-in group, the buyer's
 * included, but this follow is about the company side only, so it sits one place ahead of that check on the two
 * seller desk groups in routes/web.php and nowhere else, and it is a Livewire persistent middleware so a component
 * on a seller desk page follows too. It is deliberately NOT in the web group, not on the buyer's signed-in groups
 * and not on Jetstream's pages (a shopper's own profile is one of those). The shop, a product, the cart, checkout,
 * placing and paying for an order, Paystack's callback and webhook, guest order pages, a buyer's account, the
 * operators' desk, sign-in and the health check never reach it: nobody is looked up, nothing is read from the
 * cache, InfoDot is not asked and nothing is written, whoever is signed in. DESK says the same thing a second time
 * in code, so a buyer's route that is one day added to a seller group still does not follow.
 *
 * The one picture the desk serves (PICTURES) is passed through as well: a page of return photos must not ask for
 * each picture. Nothing is missed by that, because the controller answers every picture from the database (the
 * return must be one asked of the signed-in seller).
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Emall is not one of
 * the platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out before the route runs, so nothing is left
 * half done: no order, parcel, refund or payment is changed by it.
 */
class FollowBusinessContext
{
    /** The seller desk: the only routes this ever acts on. */
    public const DESK = ['seller.*'];

    /** Pictures the desk serves, answered from the database by their own controller: never followed. */
    public const PICTURES = ['seller.returns.photo'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->routeIs(...self::DESK) || $request->routeIs(...self::PICTURES)
            || ! $request->hasSession() || filled($request->bearerToken())) {
            return $next($request);
        }

        // The browser session's person, as EnsureCompanyEntitled reads them.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team, and their own workspace opens the next time the current team is read.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /** As EnsureCompanyEntitled tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Livewire shows whatever a refused update answers; a plain 401 tells it the session is over.
        if ($request->expectsJson() || $this->isLivewire($request)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
