<?php

namespace App\Console\Commands;

use App\Enums\ReturnStatus;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\OrderItem;
use App\Models\ReturnRequest;
use App\Models\Store;
use App\Models\Team;
use App\Models\User;
use App\Services\Seller\SellerParcels;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what in its Dot.Emall shop waits for the seller, and the figures for
 * its Dot.Emall card. A company's shops are the stores that carry its team; the seller pages belong to the store's owner, so every item
 * goes to that owner when they signed in through InfoDot (else to the company's owners and admins). What waits is the seller pages' own:
 * parcels in the "To ship" tab, with the day they should be posted by (SellerParcels::shipBy), and returns waiting for the seller's
 * answer, with the day the answer is due.
 *
 * Buyers are private: an item names the order number or the product, never a buyer's name or address. Each report is the company's whole
 * current set ("complete"), so anything shipped or answered drops out on the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'emall:report-activity';

    protected $description = 'Send each linked company\'s parcels to ship and returns to answer to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub, SellerParcels $parcels): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, $parcels, &$sent, &$failed) {
                $stores = Store::query()->where('team_id', $team->id)->orderBy('id')->get();

                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($stores->all(), $parcels),
                        'complete' => true,
                        'summary' => $this->summary($stores->all(), $parcels),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Emall on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Emall card, across its shops. A figure with nothing in it is still sent, so the card can say none.
     *
     * @param  list<Store>  $stores
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(array $stores, SellerParcels $parcels): array
    {
        $count = fn (string $tab) => array_sum(array_map(fn (Store $s) => $parcels->query($s, $tab)->count(), $stores));
        $toShip = $count('to_ship');
        $onTheWay = $count('on_the_way');
        $unpaid = $count('unpaid');
        $returns = array_sum(array_map(fn (Store $s) => $this->returnsToAnswer($s)->count(), $stores));

        return [
            ['label' => 'To ship', 'count' => $toShip, 'tone' => $toShip > 0 ? 'attention' : 'normal', 'url' => route('seller.orders.index', ['tab' => 'to_ship'])],
            ['label' => 'Returns to answer', 'count' => $returns, 'tone' => $returns > 0 ? 'attention' : 'normal', 'url' => route('seller.returns')],
            ['label' => 'On the way', 'count' => $onTheWay, 'tone' => 'normal', 'url' => route('seller.orders.index', ['tab' => 'on_the_way'])],
            ['label' => 'Awaiting payment', 'count' => $unpaid, 'tone' => 'normal', 'url' => route('seller.orders.index', ['tab' => 'unpaid'])],
        ];
    }

    /**
     * @param  list<Store>  $stores
     * @return list<array<string, string>>
     */
    private function items(array $stores, SellerParcels $parcels): array
    {
        $today = CarbonImmutable::today();
        $items = collect();

        foreach ($stores as $store) {
            $owner = User::query()->find($store->owner_id);

            $parcelsToShip = OrderGroup::query()->whereIn('id', $parcels->query($store, 'to_ship')->select('id'))->with('order')->orderBy('id')->limit(self::LIMIT)->get();
            $orders = Order::query()->whereIn('id', $parcelsToShip->pluck('order_id'))->get()->keyBy('id');
            $items = $items->concat($parcelsToShip->map(function (OrderGroup $parcel) use ($parcels, $orders, $owner, $today) {
                $by = CarbonImmutable::instance($parcels->shipBy($parcel) ?? $today);
                $order = $orders->get($parcel->order_id);

                return $this->dated('parcel-'.$parcel->id, $order ? 'Ship order '.$order->reference() : 'Ship a parcel', 'Post by', $by, $today,
                    route('seller.orders.show', $parcel), $owner);
            }));

            $returns = $this->returnsToAnswer($store)->orderBy('respond_by')->orderBy('id')->limit(self::LIMIT)->get();
            $products = OrderItem::query()->whereIn('id', $returns->pluck('order_item_id'))->pluck('product_name', 'id');
            $items = $items->concat($returns->map(function (ReturnRequest $return) use ($products, $owner, $today) {
                $by = CarbonImmutable::instance($return->respond_by ?? $today);
                $product = $products->get($return->order_item_id);

                return $this->dated('return-'.$return->id, $product ? 'Return to answer: '.$product : 'Return to answer', 'Answer by', $by, $today,
                    route('seller.returns.show', $return->id), $owner);
            }));
        }

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)
            ->map(fn (array $item) => array_filter($item, fn ($v) => $v !== null))->values()->all();
    }

    /**
     * Returns asked of the store's owner and not yet answered (the "Waiting for you" tab).
     *
     * @return Builder<ReturnRequest>
     */
    private function returnsToAnswer(Store $store): Builder
    {
        return ReturnRequest::query()->where('seller_id', $store->owner_id)->where('status', ReturnStatus::Requested->value);
    }

    /**
     * An item with a deadline: overdue when the day has passed, due today, or due soon.
     *
     * @return array<string, string|null>
     */
    private function dated(string $id, string $title, string $verb, CarbonImmutable $by, CarbonImmutable $today, string $url, ?User $owner): array
    {
        $day = $by->startOfDay();
        [$kind, $what, $priority] = match (true) {
            $day->lt($today) => ['overdue', $verb.' '.$day->format('j M').', now late', 'high'],
            $day->eq($today) => ['due_today', $verb.' today', 'high'],
            default => ['due_soon', $verb.' '.$day->format('j M'), 'normal'],
        };
        $person = $owner?->infodot_user_uuid;

        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'due' => $day->toDateString(),
            'url' => $url,
            'at' => ($day->lte($today) ? $today : $day->subDay())->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ];
    }
}
