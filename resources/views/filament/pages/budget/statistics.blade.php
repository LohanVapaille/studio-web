@php
    use App\Support\Money;

    $b = $this->breakdown;
    $pct = fn (?float $r) => $r === null ? '—' : Money::percent($r);
    // Écart avec le mois précédent : une hausse de dépense est « mauvaise »
    $delta = fn (float $d) => $d == 0.0 ? '=' : ($d > 0 ? '▲ +' : '▼ −') . Money::eur(abs($d));
    $deltaClass = fn (float $d) => $d > 0 ? 'is-bad' : ($d < 0 ? 'is-good' : '');
@endphp

<x-filament-panels::page>
    <div class="bdg">
        {{-- Sélecteur de mois --}}
        <nav class="bdg-month" aria-label="Choisir le mois">
            <a href="{{ request()->url() }}?month={{ $b['prev'] }}" class="bdg-month__arrow" aria-label="Mois précédent">‹</a>
            <label class="bdg-sr" for="bdg-month-select">Mois affiché</label>
            <select id="bdg-month-select" class="bdg-month__select"
                    onchange="window.location.href = '{{ request()->url() }}?month=' + this.value">
                @foreach ($this->monthOptions as $value => $label)
                    <option value="{{ $value }}" @selected($value === $b['month'])>{{ $label }}</option>
                @endforeach
            </select>
            <a href="{{ request()->url() }}?month={{ $b['next'] }}" class="bdg-month__arrow" aria-label="Mois suivant">›</a>
            @unless ($b['isCurrent'])
                <a href="{{ request()->url() }}" class="bdg-month__today">Aujourd'hui</a>
            @endunless
        </nav>

        {{-- Dépenses du mois face au budget --}}
        <section class="bdg-card" aria-labelledby="bdg-month-title">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title" id="bdg-month-title">Dépenses de {{ $b['label'] }}</h2>
                <p class="bdg-card__sub">Clique sur une catégorie pour voir ses opérations du mois.</p>
            </header>

            <dl class="bdg-spend is-{{ $b['status'] }}">
                <div class="bdg-spend__main">
                    <dt>Dépensé</dt>
                    <dd>
                        <strong>{{ Money::eur($b['total']) }}</strong>
                        @if ($b['budget'] > 0)
                            <span class="bdg-spend__of">/ {{ Money::eur($b['budget'], decimals: 0) }} · {{ $pct($b['ratio']) }}</span>
                        @endif
                    </dd>
                    @if ($b['budget'] > 0)
                        <span class="bdg-bar" role="presentation">
                            <span class="bdg-bar__fill" style="width: {{ min(100, round($b['ratio'] * 100, 1)) }}%"></span>
                            @if ($b['planned'] > 0 && $b['ratio'] < 1)
                                <span class="bdg-bar__planned" style="width: {{ min(100 - min(100, $b['ratio'] * 100), round($b['planned'] / $b['budget'] * 100, 1)) }}%"></span>
                            @endif
                        </span>
                    @endif
                </div>
                <div>
                    <dt>{{ $b['budget'] > 0 && $b['total'] > $b['budget'] ? 'Dépassement' : 'Reste du budget' }}</dt>
                    <dd class="{{ $b['budget'] > 0 && $b['total'] > $b['budget'] ? 'is-bad' : '' }}">
                        {{ $b['budget'] > 0 ? Money::eur(abs($b['budget'] - $b['total'])) : '—' }}
                    </dd>
                </div>
                <div>
                    <dt>Catégories dépassées</dt>
                    <dd class="{{ $b['overCount'] ? 'is-bad' : 'is-good' }}">
                        {{ $b['overCount'] ? '▲ ' . $b['overCount'] : '✓ aucune' }}
                        @if ($b['warnCount'])
                            <small class="bdg-spend__warn">+ {{ $b['warnCount'] }} à ≥ 80 %</small>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>vs {{ $b['previousLabel'] }}</dt>
                    <dd class="{{ $deltaClass($b['delta']) }}">{{ $delta($b['delta']) }}</dd>
                </div>
                @if ($b['planned'] > 0)
                    <div>
                        <dt>Encore prévu</dt>
                        <dd>{{ Money::eur($b['planned']) }}</dd>
                    </div>
                @endif
            </dl>

            <div class="bdg-cats bdg-cats--month" role="table" aria-label="Dépenses de {{ $b['label'] }} par catégorie">
                <div class="bdg-cats__row bdg-cats__row--head" role="row">
                    <span role="columnheader">Catégorie</span>
                    <span role="columnheader">Dépensé / budget</span>
                    <span role="columnheader">Reste</span>
                    <span role="columnheader">vs mois préc.</span>
                    <span role="columnheader">Opérations</span>
                </div>
                @forelse ($b['rows'] as $c)
                    <div class="bdg-cats__row is-{{ $c['status'] }}" role="row">
                        <span class="bdg-cats__name" role="cell">
                            <a href="{{ $this->operationsUrl(['budget_category_id' => $c['id'] ?? 'none']) }}" class="bdg-cats__link">
                                <span aria-hidden="true">{{ $c['icon'] }}</span> {{ $c['name'] }}
                            </a>
                        </span>
                        <span class="bdg-cats__progress" role="cell">
                            <span class="bdg-cats__figures">
                                <strong>{{ Money::eur($c['spent']) }}</strong>
                                @if ($c['budget'] !== null)
                                    / {{ Money::eur($c['budget'], decimals: 0) }}
                                    <span class="bdg-cats__pct">{{ $pct($c['ratio']) }}@if ($c['status'] === 'over') ▲@endif</span>
                                @elseif ($c['share'] !== null && $c['spent'] > 0)
                                    <span class="bdg-cats__share">{{ $pct($c['share']) }} des dépenses · sans budget</span>
                                @endif
                                @if ($c['planned'] > 0)
                                    <span class="bdg-cats__planned">+ {{ Money::eur($c['planned']) }} prévus</span>
                                @endif
                            </span>
                            @if ($c['budget'])
                                <span class="bdg-bar" role="presentation">
                                    <span class="bdg-bar__fill" style="width: {{ min(100, round($c['ratio'] * 100, 1)) }}%"></span>
                                    @if ($c['planned'] > 0 && $c['ratio'] < 1)
                                        <span class="bdg-bar__planned" style="width: {{ min(100 - min(100, $c['ratio'] * 100), round($c['planned'] / $c['budget'] * 100, 1)) }}%"></span>
                                    @endif
                                </span>
                            @endif
                        </span>
                        <span class="bdg-cats__rest" role="cell">
                            @if ($c['remaining'] === null)
                                —
                            @elseif ($c['remaining'] < 0)
                                <span class="is-bad">dépassé de {{ Money::eur(-$c['remaining']) }}</span>
                            @else
                                {{ Money::eur($c['remaining']) }}
                            @endif
                        </span>
                        <span class="bdg-cats__avg {{ $deltaClass($c['delta']) }}" role="cell">
                            <span class="bdg-cats__mobile-label">vs mois préc. </span>{{ $delta($c['delta']) }}
                        </span>
                        <span class="bdg-cats__year" role="cell">
                            {{ $c['count'] }} opé.
                        </span>
                    </div>
                @empty
                    <p class="bdg-empty">Aucune dépense ce mois-ci.</p>
                @endforelse
            </div>
        </section>

        {{-- Vue annuelle --}}
        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Dépenses par catégorie · {{ $this->year }}</h2>
                <p class="bdg-card__sub">
                    Moyenne sur {{ $this->expenses['elapsed'] }} mois écoulé(s) · clique sur un mois pour le détailler ·
                    <span class="bdg-legend is-warn">≥ 80 % du budget</span>
                    <span class="bdg-legend is-over">▲ budget dépassé</span>
                </p>
            </header>
            @include('filament.pages.budget.partials.matrix', ['matrix' => $this->expenses, 'withBudget' => true, 'selected' => $this->month, 'caption' => 'Dépenses par catégorie et par mois'])
        </section>

        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Revenus par catégorie · {{ $this->year }}</h2>
            </header>
            @include('filament.pages.budget.partials.matrix', ['matrix' => $this->incomes, 'withBudget' => false, 'selected' => $this->month, 'caption' => 'Revenus par catégorie et par mois'])
        </section>
    </div>
</x-filament-panels::page>
