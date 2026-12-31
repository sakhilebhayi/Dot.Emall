{{--
  The home page, for everyone (Discovery\HomeController). Every block states where it comes from and is left out when it has nothing real to show. Layout families change from block to
  block on purpose: an editorial lead, a slim ask row, a shelf of category tiles with real counts, a scrolling strip, a side-headed ranked list, collection panels, a store spotlight.
  R-43 polish #23 (D-186): the header already holds the province chip, the sell link and the Ask Emall entry, so the "sellers near you" block, the sell band and the second Ask Emall
  button are gone; the ask band is one slim row; only the ranked list keeps a heading with its provenance beside it, the other blocks print theirs under the content.
  EA-5 (U-01): when nothing at all can be bought ($open false, Support\Catalogue) the page says Emall is opening and points at selling, help and sign-in instead of
  offering browse and ask paths that end in an empty list. A stocked shop renders exactly as before.
  Variables: $sections (HomeSection by key), $region, $shelf, $feature, $storeModels, $signedIn, $open.
--}}
@php
    $s = $sections;
    $storeUrl = function ($row) use ($storeModels) {
        $model = $storeModels->get($row['id']);

        return $model && \Illuminate\Support\Facades\Route::has('stores.show') ? route('stores.show', $model) : route('search', ['store' => [$row['id']]]);
    };
    $logo = fn ($row) => ! empty($row['logo_path']) ? \Illuminate\Support\Facades\Storage::disk('public')->url($row['logo_path']) : null;
    $popular = $s->get('searches');
    $yours = collect(['continue', 'interests', 'reorder'])->map(fn ($k) => $s->get($k))->filter();
@endphp
<x-store-layout :contained="false">
    <x-slot:title>{{ $open ? 'Shop with the total in sight' : 'Emall is opening' }}</x-slot:title>
    <x-slot:description>Dot.Emall is a marketplace for South African sellers. Search, browse by category or describe what you need; every product shows its price, delivery and total on one label before you pay.</x-slot:description>
    <x-slot:head>
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Dot.Emall">
        <meta property="og:title" content="Dot.Emall: a marketplace for South African sellers">
        <meta property="og:description" content="Search, browse by category or describe what you need. Every product shows its price, delivery and total on one label before you pay.">
        <meta property="og:url" content="{{ url('/') }}">
        @include('partials.share-image')
    </x-slot:head>
    <x-slot:location><x-disc-region-chip /></x-slot:location>

    {{-- Lead: the headline against a real product and its label, with the reason it was chosen. --}}
    <section class="ds-hero" aria-labelledby="hero-h">
        <div class="ds-container ds-hero__grid">
            @if ($open)
                <div class="ds-hero__text">
                    <h1 id="hero-h">Shop with the total in sight</h1>
                    <p>Search South African sellers, or tell Emall what you need. Every product shows its price, delivery and total.</p>
                    <div class="ds-page-header__actions">
                        <x-ds.button :href="route('categories.index')" size="lg" iconRight="arrow-right">Browse categories</x-ds.button>
                    </div>
                </div>
            @else
                <div class="ds-hero__text home-opening">
                    <h1 id="hero-h">Emall is opening</h1>
                    <p>Sellers are setting up their stores, so there is nothing to buy yet. The first products appear here as soon as their listings are approved, each with its price, delivery and total on one label.</p>
                    <div class="ds-page-header__actions">
                        <x-ds.button :href="route('sell.start')" size="lg" iconRight="arrow-right">Sell on Emall</x-ds.button>
                        <x-ds.button :href="route('help.index')" size="lg" variant="quiet">How Emall works</x-ds.button>
                    </div>
                    @unless ($signedIn)
                        <p class="ds-hero__note">Have an InfoDot account? <a href="{{ \App\Support\CentralSignIn::login() }}">Sign in</a> now and your Emall account is ready when the first stores open.</p>
                    @endunless
                </div>
            @endif
            @if ($feature)
                @php($fp = $feature['product'])
                <div class="ds-hero__feature">
                    <a class="ds-hero__photo" href="{{ route('products.show', $fp) }}">
                        <img src="{{ $fp->images->first()->url() }}" alt="{{ $fp->name }}" width="720" height="720" fetchpriority="high">
                    </a>
                    <x-ds.price-label class="ds-hero__label" :price-cents="\App\Support\Money::toCents($fp->price)" :from="$fp->store?->name" :title="$fp->name" />
                    <p class="disc-hero-basis">{{ $feature['basis'] }}</p>
                </div>
            @else
                <div class="ds-label ds-hero__label ds-hero__label--solo" role="group" aria-label="How a price label reads">
                    <div class="ds-label__main"><span class="ds-label__from">Every product has one</span><span class="ds-label__from" style="color: var(--ink); font-weight: 650;">The price label</span><p style="font-size: var(--text-md);">The seller's price, in rand</p></div>
                    <div class="ds-label__perf" aria-hidden="true"></div>
                    <dl class="ds-label__rows">
                        <div class="ds-label__row"><dt>Delivery</dt><dd><small>Worked out for your address</small></dd></div>
                        <div class="ds-label__row ds-label__row--total"><dt>Total</dt><dd><small>Price plus delivery</small></dd></div>
                    </dl>
                </div>
            @endif
        </div>
    </section>

    {{-- Intent: say what you need, in one row. Popular searches follow it when there are real ones. Left out while nothing is listed: the assistant would only answer "nothing". --}}
    @if ($open)
    <section class="home-ask" aria-label="Ask Emall">
        <div class="ds-container home-ask__row">
            <form class="home-ask__form" method="get" action="{{ route('assistant') }}">
                <label class="home-ask__label" for="home-ask">Not sure what to buy? Say what you need and Emall searches the real catalogue.</label>
                <div class="home-ask__field">
                    <input class="ds-input" id="home-ask" name="text" type="text" maxlength="400" placeholder="A reliable laptop for university under R15,000">
                    <x-ds.button type="submit" icon="sparkle">Ask Emall</x-ds.button>
                </div>
            </form>
            @if ($popular)
                <div class="home-ask__popular">
                    <p class="disc-muted" id="popular-label">Popular searches</p>
                    <ul class="disc-chips" aria-labelledby="popular-label">
                        @foreach (array_slice($popular->items, 0, 6) as $row)<li><a class="disc-chip" href="{{ route('search', ['q' => $row['query']]) }}">{{ $row['query'] }}</a></li>@endforeach
                    </ul>
                    <p class="disc-basis">{{ $popular->basis }}</p>
                </div>
            @endif
        </div>
    </section>
    @else
    {{-- While the shop is opening: what each kind of visitor can do today, in two ruled columns on the same sunken band the ask row uses. --}}
    <section class="home-ask home-next" aria-label="What you can do now">
        <div class="ds-container">
            <div class="home-next__cols">
                <div class="home-next__col">
                    <h2>If you sell</h2>
                    <p>Open a store with your InfoDot account. The fees, returns rule and payout timing are written down before you are asked for anything.</p>
                    <a href="{{ route('sell.start') }}">What selling involves</a>
                </div>
                <div class="home-next__col">
                    <h2>If you buy</h2>
                    <p>Nothing is listed yet. Read how prices, delivery and returns work, so the first label you see makes sense.</p>
                    <a href="{{ route('help.index') }}">Read the help pages</a>
                </div>
            </div>
        </div>
    </section>
    @endif

    <div class="ds-container disc-home">
        {{-- Returning shoppers: their own history, private to them. --}}
        @foreach ($yours as $section)
            <x-disc-rail :id="'home-'.$section->key" :title="$section->title" :basis="$section->basis" :items="$section->items" :eager="$loop->first ? 4 : 0"
                :link="$section->key === 'continue' ? route('recently-viewed.index') : null" link-label="See everything you viewed" />
        @endforeach

        {{-- Category shelf: tiles sized by how many products can be bought, each with a photograph of something in it. --}}
        @if ($shelf)
            <x-ds.section title="Shop by category" id="categories">
                <x-slot:actions><a href="{{ route('categories.index') }}">All categories</a></x-slot:actions>
                <ul class="disc-tiles">
                    @foreach ($shelf as $tile)
                        <li class="disc-tile @if ($loop->first && count($shelf) >= 5) disc-tile--lead @endif">
                            <a href="{{ route('categories.show', $tile['slug']) }}">
                                @if ($loop->first && count($shelf) >= 5 && count($tile['images']) >= 4)<span class="disc-tile__mosaic">@foreach ($tile['images'] as $shot)<img src="{{ $shot }}" alt="" width="240" height="240" loading="lazy" decoding="async">@endforeach</span>@elseif ($tile['image'])<img src="{{ $tile['image'] }}" alt="" width="480" height="480" loading="lazy" decoding="async">@else<span class="disc-tile__noimg"><x-ds.icon name="image" :size="32" /></span>@endif
                                <span class="disc-tile__label"><strong>{{ $tile['name'] }}</strong><span>{{ $tile['basis'] }}</span></span>
                            </a>
                        </li>
                    @endforeach
                </ul>
                <p class="home-basis">Largest first, by the number of products you can buy today.</p>
            </x-ds.section>
        @endif

        {{-- New arrivals: a strip. --}}
        @if ($s->has('new_arrivals'))
            <x-disc-rail id="new-arrivals" :title="$s['new_arrivals']->title" :basis="$s['new_arrivals']->basis" :items="$s['new_arrivals']->items" :eager="! $yours->count() ? 4 : 0" :link="route('search', ['sort' => 'newest'])" link-label="See all new listings" />
        @endif

        {{-- Trending: a ranked list with the numbers it is ranked by, the one block with its heading set beside the list instead of over it. --}}
        @if ($s->has('trending'))
            @php($trend = $s['trending'])
            <section class="home-side" id="trending" aria-labelledby="trending-h">
                <div class="home-side__head">
                    <h2 id="trending-h">{{ $trend->title }}</h2>
                    <p class="disc-muted">{{ $trend->basis }}</p>
                </div>
                <ol class="disc-ranked">
                    @foreach (array_slice($trend->items, 0, 6) as $item)
                        @php($p = $item->product)
                        <li>
                            <span class="disc-ranked__n ds-code" aria-hidden="true">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                            @if ($p->images->isNotEmpty())<img src="{{ $p->images->first()->cardUrl() }}" alt="" width="96" height="96" loading="lazy" decoding="async">@else<span class="disc-ranked__noimg"></span>@endif
                            <div class="disc-ranked__text">
                                <a href="{{ route('products.show', $p) }}">{{ $p->name }}</a>
                                <span class="disc-muted">{{ $item->basis }}</span>
                            </div>
                            <x-ds.price :amount="$p->price" size="sm" />
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

        {{-- Collections: editorial panels. --}}
        @if ($s->has('collections'))
            @php($cols = $s['collections'])
            <x-ds.section :title="$cols->title" id="collections">
                <x-slot:actions><a href="{{ route('collections.index') }}">All collections</a></x-slot:actions>
                {{-- The lead panel takes a full row; the rest sit in an even grid (never a trailing empty third): 1, 2 or 3 columns by how many follow it. --}}
                @php($restCols = [1 => 1, 2 => 2, 3 => 3, 4 => 2][max(0, count($cols->items) - 1)] ?? 3)
                <div class="disc-collections" style="--rest-cols: {{ $restCols }}">
                    @foreach ($cols->items as $row)
                        <x-disc-collection-panel :collection="$row['collection']" :preview="$row['preview']" :basis="$row['basis']" :large="$loop->first" />
                    @endforeach
                </div>
                <p class="home-basis">{{ $cols->basis }}</p>
            </x-ds.section>
        @endif

        {{-- Stores: a spotlight on the first, the rest in a list. --}}
        @if ($s->has('stores'))
            @php($st = $s['stores'])
            <x-ds.section :title="$st->title" id="stores">
                <x-slot:actions><a href="{{ emall_route('stores.index') !== '#' ? emall_route('stores.index') : route('search') }}">All stores</a></x-slot:actions>
                <div class="disc-spot">
                    @php($lead = $st->items[0])
                    <article class="disc-spot__lead">
                        <x-ds.avatar :name="$lead['name']" :src="$logo($lead)" size="lg" />
                        <h3><a href="{{ $storeUrl($lead) }}">{{ $lead['name'] }}</a></h3>
                        <p class="disc-muted">{{ $lead['basis'] }}</p>
                        <x-ds.button :href="$storeUrl($lead)" variant="quiet" iconRight="arrow-right">See what they sell</x-ds.button>
                    </article>
                    <ul class="disc-spot__list">
                        @foreach (array_slice($st->items, 1) as $row)
                            <li><x-ds.avatar :name="$row['name']" :src="$logo($row)" /><div><a href="{{ $storeUrl($row) }}">{{ $row['name'] }}</a><span class="disc-muted">{{ $row['basis'] }}</span></div></li>
                        @endforeach
                    </ul>
                </div>
                <p class="home-basis">{{ $st->basis }}</p>
            </x-ds.section>
        @endif

        {{-- Local: only when a province is known. --}}
        @if ($s->has('local'))
            @php($local = $s['local'])
            <x-ds.section :title="$local->title" id="local">
                <ul class="disc-spot__list disc-spot__list--wide">
                    @foreach ($local->items as $row)
                        <li><x-ds.avatar :name="$row['name']" /><div><a href="{{ $storeUrl($row) }}">{{ $row['name'] }}</a><span class="disc-muted">{{ $row['basis'] }}</span></div></li>
                    @endforeach
                </ul>
                <p class="home-basis">{{ $local->basis }}</p>
            </x-ds.section>
        @endif
    </div>
</x-store-layout>
