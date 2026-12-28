{{--
    Componente de identificación social ligera obligatoria (Facebook / Google) sin cuentas locales.
    Verifica la autoría en un clic para proteger todos los formularios ciudadanos contra el spam.
--}}
@php
    /** @var array{provider: string, id: string, name: string, email: ?string, avatar: ?string}|null $socialIdentity */
    $socialIdentity = session('public_social_identity');
    $authUser = auth()->user();
@endphp

<div class="rounded-xl border border-slate-300 bg-slate-50 p-4 text-left">
    @if($socialIdentity)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                @if(!empty($socialIdentity['avatar']))
                    <img src="{{ $socialIdentity['avatar'] }}" alt="{{ $socialIdentity['name'] }}" class="h-10 w-10 rounded-full border border-slate-300 object-cover">
                @else
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-blue-900 font-bold text-white">
                        {{ mb_substr($socialIdentity['name'], 0, 1) }}
                    </span>
                @endif
                <div>
                    <p class="text-sm font-bold text-slate-950">
                        {{ __('messages.social_connected_as', ['name' => $socialIdentity['name'], 'provider' => ucfirst($socialIdentity['provider'])]) }}
                    </p>
                    <p class="text-xs text-slate-700">{{ __('messages.social_verified_session_note') }}</p>
                </div>
            </div>
            <button
                type="button"
                onclick="event.preventDefault(); var f = document.createElement('form'); f.method = 'POST'; f.action = '{{ route('social.disconnect') }}'; var csrf = document.createElement('input'); csrf.type = 'hidden'; csrf.name = '_token'; csrf.value = '{{ csrf_token() }}'; f.appendChild(csrf); document.body.appendChild(f); f.submit();"
                class="inline-flex items-center rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-bold text-slate-900 hover:bg-slate-100 cursor-pointer"
            >
                {{ __('messages.social_disconnect') }}
            </button>
        </div>
        <input type="hidden" name="author_name" value="{{ $socialIdentity['name'] }}">
        @if(!empty($socialIdentity['email']))
            <input type="hidden" name="author_email" value="{{ $socialIdentity['email'] }}">
        @endif
    @elseif($authUser)
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-blue-900 font-bold text-white">
                    {{ mb_substr($authUser->name, 0, 1) }}
                </span>
                <div>
                    <p class="text-sm font-bold text-slate-950">
                        {{ __('messages.social_connected_as', ['name' => $authUser->name, 'provider' => 'Desde Chipiona']) }}
                    </p>
                    <p class="text-xs text-slate-700">{{ __('messages.social_verified_session_note') }}</p>
                </div>
            </div>
        </div>
        <input type="hidden" name="author_name" value="{{ $authUser->name }}">
        <input type="hidden" name="author_email" value="{{ $authUser->email }}">
    @else
        <div class="space-y-3.5">
            <div>
                <p class="text-sm font-bold text-slate-950">{{ __('messages.social_required_title') }}</p>
                <p class="text-xs text-slate-700 mt-1 leading-relaxed">{{ __('messages.social_required_desc') }}</p>
            </div>
            @php
                $isLocalOrTesting = app()->environment(['local', 'testing']);
                $showFacebook = ! empty(config('services.facebook.client_id'));
                $showGoogle = $isLocalOrTesting || ! empty(config('services.google.client_id'));
                $telegramBotUsername = ltrim((string) config('services.telegram.bot_username', ''), '@');
                $telegramBotToken = (string) config('services.telegram.bot_token', '');
                $telegramBotId = '';
                if (str_contains($telegramBotToken, ':')) {
                    $candidateBotId = strstr($telegramBotToken, ':', true);
                    if (is_string($candidateBotId) && ctype_digit($candidateBotId)) {
                        $telegramBotId = $candidateBotId;
                    }
                }
                $hasTelegramCredentials = $telegramBotUsername !== '' && $telegramBotId !== '';
                $showTelegramDemo = $isLocalOrTesting && ! $hasTelegramCredentials;
                $telegramCallbackUrl = route('social.telegram.callback', ['return' => url()->current()]);
            @endphp
            <div class="flex flex-wrap items-center gap-2.5 pt-0.5">
                @if($showFacebook)
                    <a
                        href="{{ route('social.redirect', ['provider' => 'facebook']) }}"
                        class="inline-flex items-center gap-2 rounded-lg bg-[#145dbf] px-3.5 py-2 text-xs font-bold text-white shadow-xs hover:bg-[#0f4896] transition-colors"
                    >
                        <svg class="h-4 w-4 fill-current" viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12c0-5.52-4.48-10-10-10S2 6.48 2 12c0 4.84 3.44 8.87 8 9.8V15H8v-3h2V9.5C10 7.57 11.57 6 13.5 6H16v3h-2c-.55 0-1 .45-1 1v2h3v3h-3v6.95c5.05-.5 9-4.76 9-9.95z"/></svg>
                        <span>{{ __('messages.social_connect_facebook') }}</span>
                    </a>
                @endif
                @if($showGoogle)
                    <a
                        href="{{ route('social.redirect', ['provider' => 'google']) }}"
                        class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-bold text-slate-900 shadow-xs hover:bg-slate-100 transition-colors"
                    >
                        <svg class="h-4 w-4" viewBox="0 0 24 24" aria-hidden="true"><path fill="#EA4335" d="M12 10.2v3.9h5.5c-.2 1.3-1.5 3.8-5.5 3.8-3.3 0-6-2.7-6-6s2.7-6 6-6c1.9 0 3.1.8 3.8 1.5l2.6-2.5C16.8 3.4 14.6 2.5 12 2.5 6.8 2.5 2.5 6.8 2.5 12s4.3 9.5 9.5 9.5c5.5 0 9.1-3.9 9.1-9.3 0-.6-.1-1.1-.2-1.6H12z"/></svg>
                        <span>{{ __('messages.social_connect_google') }}</span>
                    </a>
                @endif
                @if($hasTelegramCredentials)
                    <button
                        type="button"
                        data-telegram-login-button="{{ $telegramBotUsername }}"
                        onclick="window.dcTelegramLogin && window.dcTelegramLogin(@js($telegramCallbackUrl))"
                        class="inline-flex items-center gap-2 rounded-lg bg-[#229ED9] px-3.5 py-2 text-xs font-bold text-white shadow-xs hover:bg-[#1b86ba] transition-colors cursor-pointer"
                    >
                        <svg class="h-4 w-4 fill-current" viewBox="0 0 24 24" aria-hidden="true"><path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z"/></svg>
                        <span>{{ __('messages.social_connect_telegram') }}</span>
                    </button>
                    @once
                        <script async src="https://telegram.org/js/telegram-widget.js?22"></script>
                        <script>
                            (function () {
                                var botId = @json($telegramBotId);
                                var lang = @json(app()->getLocale());
                                var defaultCallbackUrl = @json($telegramCallbackUrl);

                                function redirectWithTelegramAuth(callbackUrl, user) {
                                    if (!user || typeof user !== 'object' || !user.hash) {
                                        return;
                                    }

                                    var url = callbackUrl || defaultCallbackUrl;
                                    var sep = url.indexOf('?') >= 0 ? '&' : '?';
                                    var params = [];

                                    for (var key in user) {
                                        if (Object.prototype.hasOwnProperty.call(user, key) && user[key] !== null && user[key] !== undefined) {
                                            params.push(encodeURIComponent(key) + '=' + encodeURIComponent(user[key]));
                                        }
                                    }

                                    if (params.length > 0) {
                                        window.location.href = url + sep + params.join('&');
                                    }
                                }

                                function consumeTgAuthResultHash() {
                                    var re = /[#\?\&]tgAuthResult=([A-Za-z0-9\-_=]*)$/;
                                    try {
                                        var hash = window.location.hash.toString();
                                        var match = hash.match(re);
                                        if (!match) {
                                            return;
                                        }

                                        window.location.hash = hash.replace(re, '');
                                        var data = (match[1] || '').replace(/-/g, '+').replace(/_/g, '/');
                                        var pad = data.length % 4;
                                        if (pad > 1) {
                                            data += new Array(5 - pad).join('=');
                                        }

                                        var binary = window.atob(data);
                                        var bytes = new Uint8Array(binary.length);
                                        for (var i = 0; i < binary.length; i++) {
                                            bytes[i] = binary.charCodeAt(i);
                                        }
                                        var json = typeof TextDecoder !== 'undefined'
                                            ? new TextDecoder('utf-8').decode(bytes)
                                            : decodeURIComponent(escape(binary));

                                        redirectWithTelegramAuth(defaultCallbackUrl, JSON.parse(json));
                                    } catch (e) {}
                                }

                                consumeTgAuthResultHash();

                                window.dcTelegramLogin = function (callbackUrl) {
                                    var targetCallback = callbackUrl || defaultCallbackUrl;

                                    if (window.Telegram && window.Telegram.Login && typeof window.Telegram.Login.auth === 'function') {
                                        window.Telegram.Login.auth(
                                            { bot_id: botId, lang: lang },
                                            function (user) {
                                                redirectWithTelegramAuth(targetCallback, user);
                                            }
                                        );
                                        return;
                                    }

                                    var origin = window.location.origin || (window.location.protocol + '//' + window.location.hostname);
                                    window.location.href = 'https://oauth.telegram.org/auth?bot_id='
                                        + encodeURIComponent(botId)
                                        + '&origin=' + encodeURIComponent(origin)
                                        + '&lang=' + encodeURIComponent(lang)
                                        + '&return_to=' + encodeURIComponent(window.location.href);
                                };
                            })();
                        </script>
                    @endonce
                @elseif($showTelegramDemo)
                    <a
                        href="{{ $telegramCallbackUrl }}"
                        class="inline-flex items-center gap-2 rounded-lg bg-[#229ED9] px-3.5 py-2 text-xs font-bold text-white shadow-xs hover:bg-[#1b86ba] transition-colors"
                    >
                        <svg class="h-4 w-4 fill-current" viewBox="0 0 24 24" aria-hidden="true"><path d="M11.944 0A12 12 0 0 0 0 12a12 12 0 0 0 12 12 12 12 0 0 0 12-12A12 12 0 0 0 12 0a12 12 0 0 0-.056 0zm4.962 7.224c.1-.002.321.023.465.14a.506.506 0 0 1 .171.325c.016.093.036.306.02.472-.18 1.898-.962 6.502-1.36 8.627-.168.9-.499 1.201-.82 1.23-.696.065-1.225-.46-1.9-.902-1.056-.693-1.653-1.124-2.678-1.8-1.185-.78-.417-1.21.258-1.91.177-.184 3.247-2.977 3.307-3.23.007-.032.014-.15-.056-.212s-.174-.041-.249-.024c-.106.024-1.793 1.14-5.061 3.345-.48.33-.913.49-1.302.48-.428-.008-1.252-.241-1.865-.44-.752-.245-1.349-.374-1.297-.789.027-.216.325-.437.893-.663 3.498-1.524 5.83-2.529 6.998-3.014 3.332-1.386 4.025-1.627 4.476-1.635z"/></svg>
                        <span>{{ __('messages.social_connect_telegram') }}</span>
                    </a>
                @endif
            </div>
        </div>
    @endif
</div>
