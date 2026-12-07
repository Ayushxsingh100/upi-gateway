@extends('layouts.base')
@section('title', 'Accept UPI payments directly in your bank account')

@section('body')
<div class="bg-white">
    @include('layouts.public-nav')

    {{-- Hero --}}
    <section class="relative overflow-hidden bg-white">
        <div class="absolute inset-0 -z-0" style="background: radial-gradient(900px circle at 80% -10%, rgb(99 102 241 / .13), transparent 55%), radial-gradient(600px circle at 5% 100%, rgb(14 165 233 / .09), transparent 55%);"></div>
        <div class="absolute top-16 right-0 w-80 h-80 bg-brand-100/30 rounded-full blur-3xl -z-0 pointer-events-none"></div>
        <div class="absolute bottom-0 left-0 w-64 h-64 bg-sky-100/30 rounded-full blur-3xl -z-0 pointer-events-none"></div>
        <div class="relative mx-auto max-w-6xl px-4 sm:px-6 pt-16 pb-20 lg:pt-24 lg:pb-28 grid lg:grid-cols-2 gap-16 items-center">
            <div>
                @if (config('auth.allow_registration', false))
                <a href="{{ route('register') }}" class="inline-flex items-center gap-2 rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700 ring-1 ring-inset ring-brand-600/20 hover:bg-brand-100 transition-colors">
                    <span class="flex h-2 w-2 rounded-full bg-brand-500 animate-pulse"></span>
                    Self-hosted UPI payment orchestration
                    <x-icon name="arrow-right" class="w-3 h-3" />
                </a>
                @endif
                <h1 class="mt-6 text-4xl sm:text-5xl lg:text-[3.5rem] font-extrabold tracking-tight text-slate-900 leading-[1.08]">
                    Accept UPI payments
                    <span class="relative whitespace-nowrap">
                        <span class="bg-gradient-to-r from-brand-600 to-sky-500 bg-clip-text text-transparent">directly</span>
                        <svg class="absolute -bottom-1 left-0 w-full" viewBox="0 0 200 8" fill="none" preserveAspectRatio="none"><path d="M0 6 Q50 0 100 4 Q150 8 200 2" stroke="url(#ug)" stroke-width="2.5" stroke-linecap="round" fill="none"/><defs><linearGradient id="ug" x1="0" y1="0" x2="200" y2="0" gradientUnits="userSpaceOnUse"><stop stop-color="#4f46e5"/><stop offset="1" stop-color="#0ea5e9"/></linearGradient></defs></svg>
                    </span>
                    in your bank account
                </h1>
                <p class="mt-6 text-lg text-slate-600 max-w-xl leading-relaxed">Create UPI payment links and QR codes, review payment evidence, and receive signed webhook notifications.</p>
                <div class="mt-10 flex flex-wrap gap-3">
                    @if (config('auth.allow_registration', false))
                    <a href="{{ route('register') }}" class="btn btn-primary btn-lg shadow-lg shadow-brand-600/30 hover:shadow-xl hover:shadow-brand-600/40 transition-all">Start for free <x-icon name="arrow-right" class="w-5 h-5" /></a>
                    @endif
                    <a href="{{ route('docs') }}" class="btn btn-secondary btn-lg"><x-icon name="code" class="w-5 h-5" /> View API docs</a>
                </div>
                <div class="mt-10 flex flex-wrap items-center gap-x-6 gap-y-3 text-sm text-slate-500">
                    @foreach (['Self-hosted', 'Sandbox', 'Signed webhooks'] as $point)
                        <span class="flex items-center gap-1.5"><x-icon name="check-circle" class="w-4 h-4 text-emerald-500" /> {{ $point }}</span>
                    @endforeach
                </div>
            </div>

            {{-- Product mock --}}
            <div class="relative mx-auto w-full max-w-md">
                <div class="absolute -inset-4 bg-gradient-to-tr from-brand-200/50 to-sky-200/40 blur-2xl rounded-[2rem]"></div>
                <div class="relative bg-white rounded-2xl shadow-pop ring-1 ring-slate-200 overflow-hidden">
                    <div class="bg-slate-950 text-white px-6 py-5 flex items-center justify-between">
                        <div class="flex items-center gap-3">
                            <x-avatar name="Sharma Electronics" class="!bg-white/10 !text-white" />
                            <div><div class="text-xs text-slate-400">Paying to</div><div class="font-semibold text-sm">Sharma Electronics</div></div>
                        </div>
                        <div class="text-right"><div class="text-xs text-slate-400">Amount</div><div class="font-bold">₹2,499.00</div></div>
                    </div>
                    <div class="p-6 flex flex-col items-center">
                        <div class="p-3 rounded-xl ring-1 ring-slate-200">
                            <svg viewBox="0 0 29 29" class="w-40 h-40" shape-rendering="crispEdges">
                                @php
                                    // Decorative QR-like pattern for the illustration.
                                    mt_srand(7);
                                    $finder = fn ($x, $y) => ($x < 7 && $y < 7) || ($x > 21 && $y < 7) || ($x < 7 && $y > 21);
                                @endphp
                                @foreach ([[0, 0], [22, 0], [0, 22]] as [$fx, $fy])
                                    <rect x="{{ $fx }}" y="{{ $fy }}" width="7" height="7" fill="#0f172a"/><rect x="{{ $fx + 1 }}" y="{{ $fy + 1 }}" width="5" height="5" fill="white"/><rect x="{{ $fx + 2 }}" y="{{ $fy + 2 }}" width="3" height="3" fill="#0f172a"/>
                                @endforeach
                                @for ($y = 0; $y < 29; $y++)
                                    @for ($x = 0; $x < 29; $x++)
                                        @if (! $finder($x, $y) && mt_rand(0, 100) < 48)<rect x="{{ $x }}" y="{{ $y }}" width="1" height="1" fill="#0f172a"/>@endif
                                    @endfor
                                @endfor
                            </svg>
                        </div>
                        <div class="mt-4 flex gap-2">
                            @foreach ([['GPay', 'text-[#1a73e8]'], ['PhonePe', 'text-[#5f259f]'], ['Paytm', 'text-[#00baf2]'], ['BHIM', 'text-[#f47920]']] as [$app, $c])
                                <span class="rounded-full bg-slate-50 ring-1 ring-slate-200 px-2.5 py-0.5 text-[11px] font-bold {{ $c }}">{{ $app }}</span>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div class="absolute -right-4 sm:-right-10 bottom-10 bg-white rounded-xl shadow-pop ring-1 ring-slate-200 px-4 py-3 flex items-center gap-3">
                    <span class="grid place-items-center w-9 h-9 rounded-full bg-emerald-500 text-white"><x-icon name="check" class="w-5 h-5" /></span>
                    <div><div class="text-sm font-semibold text-slate-900">Payment received</div><div class="text-xs text-slate-500">₹2,499.00 · just now</div></div>
                </div>
                <div class="absolute -left-4 sm:-left-10 top-24 bg-white rounded-xl shadow-pop ring-1 ring-slate-200 px-3 py-2 flex items-center gap-2">
                    <x-icon name="link" class="w-4 h-4 text-brand-600" /><span class="font-mono text-[11px] text-slate-700">order.paid → 200 OK</span>
                </div>
            </div>
        </div>
    </section>

    {{-- Integrations strip --}}
    <section class="bg-white py-10 border-b border-slate-200/70">
        <div class="mx-auto max-w-6xl px-4 sm:px-6 text-center">
            <p class="text-xs font-semibold uppercase tracking-widest text-slate-400 mb-6">Works with all major UPI apps</p>
            <div class="flex flex-wrap justify-center items-center gap-6">
                @foreach ([
                    ['GPay', '#1a73e8', 'G'],
                    ['PhonePe', '#5f259f', 'P'],
                    ['Paytm', '#00baf2', 'P'],
                    ['BHIM', '#f47920', 'B'],
                    ['Amazon Pay', '#ff9900', 'A'],
                    ['CRED', '#1c1c1c', 'C'],
                ] as [$name, $color, $letter])
                    <div class="flex items-center gap-2 rounded-full bg-slate-50 ring-1 ring-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:ring-slate-300 transition-all">
                        <span class="w-5 h-5 rounded-full flex items-center justify-center text-white text-[10px] font-bold" style="background:{{ $color }}">{{ $letter }}</span>
                        {{ $name }}
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Features --}}
    <section id="features" class="bg-slate-50 border-y border-slate-200/70 py-20 lg:py-28">
        <div class="mx-auto max-w-6xl px-4 sm:px-6">
            <div class="max-w-2xl">
                <div class="text-sm font-semibold text-brand-600">Everything you need</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">A complete UPI checkout, without a payment aggregator</h2>
                <p class="mt-4 text-lg text-slate-600">Keep your own UPI account and get the automation of a payment gateway.</p>
            </div>
            <div class="mt-14 grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
                @foreach ([
                    ['qr', 'Dynamic QR per order', 'Every order gets a QR with the exact amount and a unique reference, so payments are matched automatically.', 'bg-violet-600'],
                    ['bolt', 'Automatic verification', 'Configured provider integrations can check transaction status. Availability depends on the provider and deployment.', 'bg-amber-500'],
                    ['banknotes', 'UPI checkout', 'Create payment links for configured UPI accounts. Payment processing and settlement depend on the selected payment path.', 'bg-emerald-600'],
                    ['link', 'Signed webhooks', 'Receive signed payment events on your server, with automatic retries.', 'bg-sky-600'],
                    ['code', 'Developer-friendly API', 'Create orders and check status with a simple REST API. Integrate in under an hour.', 'bg-brand-600'],
                    ['users', 'Multi-merchant ready', 'Multiple UPI accounts per business, a clean dashboard, and payment links you can share anywhere.', 'bg-rose-500'],
                ] as [$icon, $title, $text, $bg])
                    <div class="card p-6 hover:shadow-lg hover:-translate-y-0.5 transition-all duration-200 group">
                        <div class="grid place-items-center w-11 h-11 rounded-xl {{ $bg }} text-white shadow-sm">
                            <x-icon :name="$icon" class="w-5 h-5" />
                        </div>
                        <h3 class="mt-5 font-semibold text-slate-900 group-hover:text-brand-700 transition-colors">{{ $title }}</h3>
                        <p class="mt-2 text-sm text-slate-600 leading-relaxed">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- How it works --}}
    <section id="how" class="py-20 lg:py-28">
        <div class="mx-auto max-w-6xl px-4 sm:px-6 grid lg:grid-cols-2 gap-16 items-center">
            <div>
                <div class="text-sm font-semibold text-brand-600">How it works</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">Live in four simple steps</h2>
                <ol class="mt-10 space-y-8">
                    @foreach ([
                        ['Connect your UPI', 'Add your Paytm for Business or any UPI ID in the dashboard.'],
                        ['Create an order', 'Call our API from your website, or create a payment link from the dashboard.'],
                        ['Customer pays', 'They scan the dynamic QR or tap their favourite UPI app on mobile.'],
                        ['You get notified', 'We verify the payment and send a signed webhook to your server.'],
                    ] as [$title, $text])
                        <li class="flex gap-5">
                            <span class="grid place-items-center w-10 h-10 rounded-full bg-brand-50 text-brand-700 font-bold ring-1 ring-brand-200 shrink-0">{{ $loop->iteration }}</span>
                            <div><h3 class="font-semibold text-slate-900">{{ $title }}</h3><p class="mt-1 text-slate-600">{{ $text }}</p></div>
                        </li>
                    @endforeach
                </ol>
            </div>
            <div class="rounded-2xl bg-slate-950 shadow-pop ring-1 ring-slate-800 overflow-hidden">
                <div class="flex items-center gap-2 px-4 py-3 border-b border-slate-800">
                    <span class="w-3 h-3 rounded-full bg-slate-700"></span><span class="w-3 h-3 rounded-full bg-slate-700"></span><span class="w-3 h-3 rounded-full bg-slate-700"></span>
                    <span class="ml-3 text-xs text-slate-400 font-mono">create-order.sh</span>
                </div>
<pre class="p-5 text-[13px] leading-relaxed font-mono text-slate-300 overflow-x-auto"><span class="text-slate-500"># Create a UPI order</span>
<span class="text-sky-400">curl</span> -X POST {{ url('/api/v1/orders') }} \
  -H <span class="text-emerald-400">"X-Api-Key: key_live_..."</span> \
  -H <span class="text-emerald-400">"X-Api-Secret: sec_live_..."</span> \
  -d <span class="text-amber-300">'{"amount": 499, "client_order_id": "INV1001"}'</span>

<span class="text-slate-500"># Response</span>
{
  <span class="text-sky-300">"order_id"</span>: <span class="text-emerald-400">"ORD7K2M9XQ4B8N1LZ"</span>,
  <span class="text-sky-300">"status"</span>: <span class="text-emerald-400">"pending"</span>,
  <span class="text-sky-300">"payment_url"</span>: <span class="text-emerald-400">"{{ url('/pay') }}/ORD7K2..."</span>
}</pre>
            </div>
        </div>
    </section>

    {{-- FAQ --}}
    <section class="py-20 lg:py-28 bg-slate-50 border-t border-slate-200/70">
        <div class="mx-auto max-w-3xl px-4 sm:px-6">
            <div class="text-center mb-12">
                <div class="text-sm font-semibold text-brand-600">FAQ</div>
                <h2 class="mt-2 text-3xl font-bold tracking-tight text-slate-900">Frequently asked questions</h2>
            </div>
            <div class="space-y-3">
                @foreach ([
                    ['Which UPI apps are supported?', 'The checkout presents a UPI QR or intent where supported by the selected payment path and device.'],
                    ['How is a payment confirmed?', 'Configured integrations check provider evidence. Manual UPI references can be submitted for merchant review.'],
                    ['How do I integrate?', 'Use the REST API and webhooks, or create payment links from the merchant dashboard.'],
                    ['Can I use multiple UPI accounts?', 'Yes. Configure multiple eligible UPI accounts and account rotation from the merchant dashboard.'],
                ] as [$q, $a])
                    <details class="group card px-6 py-5 open:shadow-md transition-shadow">
                        <summary class="flex cursor-pointer list-none items-center justify-between font-semibold text-slate-900 gap-4">
                            <span>{{ $q }}</span>
                            <span class="grid place-items-center w-6 h-6 rounded-full bg-slate-100 group-open:bg-brand-100 shrink-0 transition-colors">
                                <x-icon name="chevron-down" class="w-4 h-4 text-slate-500 group-open:text-brand-600 transition group-open:rotate-180" />
                            </span>
                        </summary>
                        <p class="mt-3 text-slate-600 leading-relaxed">{{ $a }}</p>
                    </details>
                @endforeach
            </div>
        </div>
    </section>

    {{-- CTA --}}
    <section class="px-4 sm:px-6 py-20">
        <div class="relative mx-auto max-w-6xl overflow-hidden rounded-3xl bg-slate-950 px-6 py-16 sm:px-16 text-center">
            <div class="absolute inset-0" style="background: radial-gradient(700px circle at 50% -20%, rgb(79 70 229 / .7), transparent 55%), radial-gradient(400px circle at 80% 120%, rgb(14 165 233 / .4), transparent 55%);"></div>
            <div class="absolute inset-0 bg-[url('data:image/svg+xml,%3Csvg width=\'60\' height=\'60\' viewBox=\'0 0 60 60\' xmlns=\'http://www.w3.org/2000/svg\'%3E%3Cg fill=\'none\' fill-rule=\'evenodd\'%3E%3Cg fill=\'%23ffffff\' fill-opacity=\'0.03\'%3E%3Cpath d=\'M36 34v-4h-2v4h-4v2h4v4h2v-4h4v-2h-4zm0-30V0h-2v4h-4v2h4v4h2V6h4V4h-4zM6 34v-4H4v4H0v2h4v4h2v-4h4v-2H6zM6 4V0H4v4H0v2h4v4h2V6h4V4H6z\'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E')] opacity-40"></div>
            <div class="relative">
                <span class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-white/80 ring-1 ring-white/20 mb-6">
                    <span class="flex h-2 w-2 rounded-full bg-emerald-400 animate-pulse"></span> Free forever · No credit card needed
                </span>
                <h2 class="text-3xl sm:text-4xl font-bold tracking-tight text-white">Start accepting UPI payments today</h2>
                <p class="mt-4 text-lg text-slate-300 max-w-xl mx-auto">Set up in minutes. No paperwork, no setup fee. Money goes directly to your bank account.</p>
                <div class="mt-8 flex flex-wrap justify-center gap-3">
                    @if (config('auth.allow_registration', false))
                    <a href="{{ route('register') }}" class="btn btn-lg bg-white text-slate-900 hover:bg-slate-100 shadow-xl">Create free account <x-icon name="arrow-right" class="w-5 h-5" /></a>
                    @endif
                    <a href="{{ route('docs') }}" class="btn btn-lg bg-white/10 text-white hover:bg-white/20 ring-1 ring-white/20"><x-icon name="code" class="w-5 h-5" /> View API docs</a>
                </div>
            </div>
        </div>
    </section>

    {{-- CTA bottom strip --}}
    <div class="bg-brand-600 py-3.5">
        <div class="mx-auto max-w-6xl px-4 sm:px-6 flex flex-col sm:flex-row items-center justify-between gap-3">
            <p class="flex items-center gap-2 text-white text-sm font-medium"><x-icon name="bolt" class="w-4 h-4" /> Join hundreds of merchants already using {{ config('app.name') }}</p>
            @if (config('auth.allow_registration', false))
            <a href="{{ route('register') }}" class="btn bg-white text-brand-700 hover:bg-brand-50 shrink-0 text-sm">Get started free <x-icon name="arrow-right" class="w-4 h-4" /></a>
            @endif
        </div>
    </div>

    <footer class="bg-slate-950 text-slate-400">
        <div class="mx-auto max-w-6xl px-4 sm:px-6 py-14 grid sm:grid-cols-2 lg:grid-cols-4 gap-10">
            <div class="lg:col-span-2">
                <x-logo dark />
                <p class="mt-4 text-sm leading-relaxed max-w-sm">{{ config('app.name') }} is a dynamic QR and payment verification service. Not a payment aggregator — payments go directly to your own UPI account.</p>
                <div class="mt-6 flex gap-3">
                    @if (config('auth.allow_registration', false))
                    <a href="{{ route('register') }}" class="btn btn-primary btn-sm">Get started</a>
                    @endif
                    <a href="{{ route('docs') }}" class="btn bg-white/10 text-white hover:bg-white/20 btn-sm">API Docs</a>
                </div>
            </div>
            <div>
                <div class="text-xs font-semibold uppercase tracking-widest text-slate-500 mb-4">Product</div>
                <ul class="space-y-3 text-sm">
                    <li><a href="{{ route('home') }}#features" class="hover:text-white transition-colors">Features</a></li>
                    <li><a href="{{ route('home') }}#how" class="hover:text-white transition-colors">How it works</a></li>
                    <li><a href="{{ route('docs') }}" class="hover:text-white transition-colors">API Docs</a></li>
                </ul>
            </div>
            <div>
                <div class="text-xs font-semibold uppercase tracking-widest text-slate-500 mb-4">Account</div>
                <ul class="space-y-3 text-sm">
                    <li><a href="{{ route('login') }}" class="hover:text-white transition-colors">Log in</a></li>
                    @if (config('auth.allow_registration', false))
                    <li><a href="{{ route('register') }}" class="hover:text-white transition-colors">Sign up free</a></li>
                    @endif
                    <li><a href="{{ route('dashboard') }}" class="hover:text-white transition-colors">Dashboard</a></li>
                </ul>
            </div>
        </div>
        <div class="border-t border-slate-800 py-5">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-500">
                <span>© {{ date('Y') }} {{ config('app.name') }}. All rights reserved.</span>
                <span>Built with <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="inline w-4 h-4 text-red-500 align-text-bottom" aria-hidden="true"><path d="M11.645 20.91l-.007-.003-.022-.012a15.247 15.247 0 0 1-.383-.218 25.18 25.18 0 0 1-4.244-3.17C4.688 15.36 2.25 12.174 2.25 8.25 2.25 5.322 4.714 3 7.688 3A5.5 5.5 0 0 1 12 5.052 5.5 5.5 0 0 1 16.313 3c2.973 0 5.437 2.322 5.437 5.25 0 3.925-2.438 7.111-4.739 9.256a25.175 25.175 0 0 1-4.244 3.17 15.247 15.247 0 0 1-.383.219l-.022.012-.007.004-.003.001a.752.752 0 0 1-.704 0l-.003-.001Z"/></svg> for Indian merchants by <a href="https://github.com/mynkdev-21/" target="_blank" rel="noopener" class="text-slate-400 hover:text-white transition-colors font-medium">Mayank Singh</a></span>
            </div>
        </div>
    </footer>
</div>
@endsection
