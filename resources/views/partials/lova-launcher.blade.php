{{-- Lanceur d'applications Lova (même système que LovaTasks, LovaTrip…). Données : $lovaNavApps (AppServiceProvider). --}}
<div class="lova-launcher" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
    <button type="button" class="lova-launcher-toggle" @click="open = !open" :aria-expanded="open.toString()"
        aria-expanded="false" aria-controls="lova-launcher-panel" aria-label="Applications Lova">
        <svg width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            @foreach ([3, 10, 17] as $cy)
                @foreach ([3, 10, 17] as $cx)
                    <circle cx="{{ $cx }}" cy="{{ $cy }}" r="2" />
                @endforeach
            @endforeach
        </svg>
    </button>

    <div id="lova-launcher-panel" class="lova-launcher-panel" x-show="open" x-transition.origin.top.right
        style="display: none;">
        <div class="lova-launcher-head">
            <img src="{{ asset('img/logo_lova.jpg') }}" alt="" width="32" height="32">
            <div>
                <strong>Applications Lova</strong>
                <span>Un compte, tous vos outils</span>
            </div>
        </div>

        <ul class="lova-launcher-grid">
            @foreach ($lovaNavApps ?? [] as $app)
                @php
                    $available = $app->isAvailable();
                    $color = preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $app->accent_color) ? $app->accent_color : '#4f46e5';
                @endphp
                <li>
                    @if ($available)
                        <a href="{{ $app->url }}" class="lova-launcher-app" target="_blank" rel="noopener"
                            style="--app-color: {{ $color }}">
                    @else
                        <div class="lova-launcher-app is-soon" style="--app-color: {{ $color }}" aria-disabled="true">
                    @endif
                            <span class="lova-launcher-icon">
                                @if ($app->logo_url)
                                    <img src="{{ $app->logo_url }}" alt="" loading="lazy" width="46" height="46">
                                @else
                                    <span aria-hidden="true">{{ $app->monogram }}</span>
                                @endif
                            </span>
                            <span class="lova-launcher-name">{{ $app->name }}</span>
                            <span class="lova-launcher-meta">
                                {{ $available ? ($app->tagline ?: $app->category) : $app->public_status }}
                            </span>
                    @if ($available)
                        </a>
                    @else
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
        @if (blank($lovaNavApps ?? null))
            <p class="lova-launcher-empty">Les applications arrivent bientôt.</p>
        @endif

        <a href="{{ route('home') }}#applications" class="lova-launcher-foot" @click="open = false">
            Découvrir l'écosystème Lova →
        </a>
    </div>
</div>
