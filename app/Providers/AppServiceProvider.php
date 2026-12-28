<?php

namespace App\Providers;

use App\Models\ApiToken;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ContentSuggestion;
use App\Models\CorrectionRequest;
use App\Models\News;
use App\Models\OfficialPhone;
use App\Models\Page;
use App\Models\Post;
use App\Models\Proverb;
use App\Models\Section;
use App\Models\SentEmail;
use App\Models\Setting;
use App\Models\Slide;
use App\Models\SocialPublication;
use App\Models\User;
use App\Observers\SocialPublishableObserver;
use App\Policies\ApiTokenPolicy;
use App\Policies\CategoryPolicy;
use App\Policies\CommentPolicy;
use App\Policies\ContentSuggestionPolicy;
use App\Policies\CorrectionRequestPolicy;
use App\Policies\NewsPolicy;
use App\Policies\OfficialPhonePolicy;
use App\Policies\PagePolicy;
use App\Policies\PostPolicy;
use App\Policies\ProverbPolicy;
use App\Policies\SectionPolicy;
use App\Policies\SentEmailPolicy;
use App\Policies\SettingPolicy;
use App\Policies\SlidePolicy;
use App\Policies\SocialPublicationPolicy;
use App\Policies\UserPolicy;
use App\Services\SeoService;
use App\Services\SettingService;
use App\Services\SocialPublishing\SocialPublisherRegistry;
use App\Support\Auth\TokenAbilities;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Spatie\Translatable\Translatable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(SeoService::class);
        $this->app->singleton(SettingService::class);
        $this->app->singleton(SocialPublisherRegistry::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        // Configuración de Spatie Translatable: fallback a español y fallbackAny
        // para garantizar que si un contenido aún no está traducido al inglés
        // se muestre siempre la versión documental en español sin dejar huecos vacíos.
        app(Translatable::class)
            ->fallback(
                fallbackLocale: (string) config('app.fallback_locale', 'es'),
                fallbackAny: true
            );

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Page::class, PagePolicy::class);
        Gate::policy(Post::class, PostPolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(Slide::class, SlidePolicy::class);
        Gate::policy(Section::class, SectionPolicy::class);
        Gate::policy(Setting::class, SettingPolicy::class);
        Gate::policy(SentEmail::class, SentEmailPolicy::class);
        Gate::policy(News::class, NewsPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);
        Gate::policy(CorrectionRequest::class, CorrectionRequestPolicy::class);
        Gate::policy(ContentSuggestion::class, ContentSuggestionPolicy::class);
        Gate::policy(Proverb::class, ProverbPolicy::class);
        Gate::policy(OfficialPhone::class, OfficialPhonePolicy::class);
        Gate::policy(ApiToken::class, ApiTokenPolicy::class);
        Gate::policy(SocialPublication::class, SocialPublicationPolicy::class);

        News::observe(SocialPublishableObserver::class);
        Page::observe(SocialPublishableObserver::class);
        Proverb::observe(SocialPublishableObserver::class);
        Post::observe(SocialPublishableObserver::class);

        $this->configureContentIngestionRateLimiters();
    }

    /**
     * Configura los limitadores de velocidad por IP (pre-autenticación) y por token Sanctum
     * para la API de ingesta de contenidos.
     */
    private function configureContentIngestionRateLimiters(): void
    {
        RateLimiter::for('content-ingestion-ip', function (Request $request): Limit {
            if ($this->app->environment('testing')) {
                return Limit::none();
            }

            return Limit::perMinute(max(1, (int) config('content_ingestion.ip_rate_limit', 120)))
                ->by('ip:'.$request->ip());
        });

        RateLimiter::for('content-ingestion', function (Request $request): Limit {
            if ($this->app->environment('testing')) {
                return Limit::none();
            }

            $tokenId = TokenAbilities::currentToken($request->user())?->id;
            $key = $tokenId !== null ? 'token:'.$tokenId : 'ip:'.$request->ip();

            return Limit::perMinute(max(1, (int) config('content_ingestion.rate_limit', 60)))->by($key);
        });

        RateLimiter::for('content-ingestion-media', function (Request $request): Limit {
            if ($this->app->environment('testing')) {
                return Limit::none();
            }

            $tokenId = TokenAbilities::currentToken($request->user())?->id;
            $key = $tokenId !== null ? 'token:'.$tokenId : 'ip:'.$request->ip();

            return Limit::perMinute(max(1, (int) config('content_ingestion.media_rate_limit', 30)))->by($key);
        });
    }
}
