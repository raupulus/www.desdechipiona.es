<footer class="bg-slate-950 text-slate-200 mt-20 border-t-4 border-orange-700">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-14">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-10">
            {{-- Columna 1: Identidad y Autoría --}}
            <div class="space-y-4">
                <div class="flex items-center gap-3">
                    <img src="{{ asset('images/logo.webp') }}" alt="" width="44" height="44" class="h-11 w-11 rounded-full border border-amber-400">
                    <div>
                        <h2 class="font-serif text-lg font-extrabold text-white">{{ setting('site_title', config('app.name')) }}</h2>
                        <p class="text-xs text-amber-300 font-semibold">https://desdechipiona.es</p>
                    </div>
                </div>
                <p class="text-sm text-slate-300 leading-relaxed">
                    {{ __('messages.footer_description') }}
                </p>
                <div class="rounded-xl border border-slate-800 bg-slate-900 p-3.5 text-xs space-y-1">
                    <p class="font-bold text-white">{{ __('messages.author_legal_nav') }}</p>
                    <p class="text-slate-300">
                        {{ __('messages.footer_author_note') }} <strong>Raúl Caro Pastorino</strong> (<a href="https://raupulus.dev" target="_blank" rel="noopener noreferrer" class="underline text-sky-300 hover:text-white">raupulus.dev</a> · <code class="text-amber-300">public@raupulus.dev</code>).
                    </p>
                </div>
            </div>

            {{-- Columna 2: Explorar Chipiona --}}
            <div>
                <h2 class="text-white text-sm font-extrabold uppercase tracking-wider mb-4">{{ __('messages.footer_explore_heading') }}</h2>
                <ul class="space-y-2.5 text-sm">
                    <li><a href="{{ route('home', ['group' => 'historia']) }}" class="text-slate-300 hover:text-white">🏛️ {{ __('filament.group_historia') }}</a></li>
                    <li><a href="{{ route('home', ['group' => 'monumentos']) }}" class="text-slate-300 hover:text-white">🗼 {{ __('filament.group_monumentos') }}</a></li>
                    <li><a href="{{ route('home', ['group' => 'playas']) }}" class="text-slate-300 hover:text-white">🏖️ {{ __('filament.group_playas') }}</a></li>
                    <li><a href="{{ route('home', ['group' => 'fauna']) }}" class="text-slate-300 hover:text-white">🦎 {{ __('filament.group_fauna') }}</a></li>
                    <li><a href="{{ route('home', ['group' => 'gastronomia']) }}" class="text-slate-300 hover:text-white">🍷 {{ __('filament.group_gastronomia') }}</a></li>
                    <li><a href="{{ route('proverbs.index') }}" class="text-slate-300 hover:text-white">🗣️ {{ __('filament.group_refranes') }}</a></li>
                </ul>
            </div>

            {{-- Columna 3: Servicios y Participación --}}
            <div>
                <h2 class="text-white text-sm font-extrabold uppercase tracking-wider mb-4">{{ __('messages.footer_services_heading') }}</h2>
                <ul class="space-y-2.5 text-sm">
                    <li><a href="{{ route('news.index') }}" class="text-slate-300 hover:text-white">📰 {{ __('messages.news_nav') }}</a></li>
                    <li><a href="{{ route('weather.index') }}" class="text-slate-300 hover:text-white">🌊 {{ __('messages.weather_tides_nav') }}</a></li>
                    <li><a href="{{ route('phones.index') }}" class="text-slate-300 hover:text-white">📞 {{ __('messages.phones_nav') }}</a></li>
                    <li><a href="{{ route('suggestions.create') }}" class="text-slate-300 hover:text-white">✍️ {{ __('messages.contribute_btn') }}</a></li>
                    <li><a href="{{ route('contact') }}" class="text-slate-300 hover:text-white">{{ __('messages.contact') }} (info@desdechipiona.es)</a></li>
                </ul>
            </div>

            {{-- Columna 4: Páginas Legales y Licencia --}}
            <div>
                <h2 class="text-white text-sm font-extrabold uppercase tracking-wider mb-4">{{ __('messages.footer_links_legal_heading') }}</h2>
                <ul class="space-y-2.5 text-sm">
                    <li><a href="{{ route('legal') }}" class="text-slate-300 hover:text-white">⚖️ {{ __('messages.authorship_box_title') }}</a></li>
                    <li><a href="{{ route('about') }}" class="text-slate-300 hover:text-white">{{ __('messages.about') }}</a></li>
                    <li><a href="{{ route('privacy') }}" class="text-slate-300 hover:text-white">{{ __('messages.privacy') }}</a></li>
                    <li>
                        <a href="{{ route('cookies') }}" class="text-slate-300 hover:text-white">{{ __('messages.cookies') }}</a>
                        <span class="text-slate-600 mx-1">·</span>
                        <button
                            type="button"
                            @click="window.dispatchEvent(new CustomEvent('chipiona-open-cookie-banner'))"
                            class="text-amber-300 underline hover:text-white cursor-pointer"
                        >
                            {{ __('messages.cookie_manage_footer') }}
                        </button>
                    </li>
                </ul>
                <div class="mt-4 flex flex-wrap gap-2 text-xs font-bold">
                    <a href="{{ setting('telegram_url', 'https://t.me/desdechipiona') }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-sky-300 hover:text-white hover:border-sky-500">Telegram</a>
                    <a href="{{ setting('facebook_url', 'https://www.facebook.com/desdechipiona') }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-300 hover:text-white hover:border-blue-500">Facebook</a>
                    <a href="{{ setting('youtube_url', 'https://www.youtube.com/@desdechipiona') }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-300 hover:text-white hover:border-rose-500">YouTube</a>
                    <a href="{{ setting('gitlab_url', 'https://gitlab.com/raupulus/www.desdechipiona.es') }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-300 hover:text-white hover:border-orange-500">GitLab</a>
                    <a href="{{ setting('github_url', 'https://github.com/raupulus/www.desdechipiona.es') }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-slate-300 hover:text-white hover:border-slate-400">GitHub</a>
                    <a href="{{ route('feed.index') }}" class="rounded-lg border border-slate-700 bg-slate-900 px-2.5 py-1.5 text-amber-300 hover:text-white hover:border-amber-500">RSS</a>
                </div>
                <div class="mt-4 rounded-xl border border-slate-800 bg-slate-900 p-3 text-xs text-slate-300 space-y-1.5">
                    <p>{{ __('messages.footer_content_license') }}</p>
                    <p class="text-slate-400">{!! __('messages.footer_software_license') !!}</p>
                </div>
            </div>
        </div>

        <div class="border-t border-slate-800 mt-10 pt-8 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs text-slate-300">
            <p>&copy; 2008 – {{ date('Y') }} {{ setting('site_title', config('app.name')) }} · Raúl Caro Pastorino. {{ __('messages.all_rights_reserved') }}.</p>
            <p>{{ __('messages.contact') }}: <a href="mailto:info@desdechipiona.es" class="underline hover:text-white">info@desdechipiona.es</a></p>
        </div>
    </div>
</footer>
