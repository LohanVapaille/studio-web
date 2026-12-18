@php
    use App\Support\Money;
    use App\Filament\Pages\Budget\Widgets\BudgetMonthlyChart;
    use App\Filament\Pages\Budget\Widgets\BudgetCategoryChart;

    $s = $this->summary;
    $o = $this->overall;
    $expenseRows = collect($s['categories'])->where('type', 'depense');
    $incomeRows = collect($s['categories'])->where('type', 'revenu')->filter(fn ($c) => $c['spent'] > 0);
    $pct = fn (?float $r) => $r === null ? '—' : Money::percent($r);
@endphp

<x-filament-panels::page>
    <div class="bdg">
        {{-- Sélecteur de mois --}}
        <nav class="bdg-month" aria-label="Choisir le mois">
            <a href="{{ request()->url() }}?month={{ $s['prev'] }}" class="bdg-month__arrow" aria-label="Mois précédent">‹</a>
            <label class="bdg-sr" for="bdg-month-select">Mois affiché</label>
            <select id="bdg-month-select" class="bdg-month__select"
                    onchange="window.location.href = '{{ request()->url() }}?month=' + this.value">
                @foreach ($this->monthOptions as $value => $label)
                    <option value="{{ $value }}" @selected($value === $s['month'])>{{ $label }}</option>
                @endforeach
            </select>
            <a href="{{ request()->url() }}?month={{ $s['next'] }}" class="bdg-month__arrow" aria-label="Mois suivant">›</a>
            @unless ($s['isCurrent'])
                <a href="{{ request()->url() }}" class="bdg-month__today">Aujourd'hui</a>
            @endunless
        </nav>

        {{-- KPI du mois --}}
        <section class="bdg-kpis" aria-label="Chiffres du mois">
            <article class="bdg-kpi bdg-kpi--income">
                <h3 class="bdg-kpi__label">Revenus</h3>
                <p class="bdg-kpi__value">{{ Money::eur($s['income']) }}</p>
                <p class="bdg-kpi__hint">
                    @if ($s['pendingIncome'] > 0)
                        + {{ Money::eur($s['pendingIncome']) }} prévus
                    @else
                        {{ $incomeRows->count() ? $incomeRows->map(fn ($c) => $c['name'])->implode(', ') : 'Aucun revenu' }}
                    @endif
                </p>
            </article>

            <article class="bdg-kpi bdg-kpi--expense">
                <h3 class="bdg-kpi__label">Dépenses</h3>
                <p class="bdg-kpi__value">{{ Money::eur($s['expense']) }}</p>
                <p class="bdg-kpi__hint">
                    @if ($s['budget'] > 0)
                        {{ $pct($s['budgetRatio']) }} du budget de {{ Money::eur($s['budget'], decimals: 0) }}
                    @else
                        Pas de budget défini
                    @endif
                    @if ($s['pendingExpense'] > 0)
                        <br>+ {{ Money::eur($s['pendingExpense']) }} prévus
                    @endif
                </p>
            </article>

            <article class="bdg-kpi bdg-kpi--savings">
                <h3 class="bdg-kpi__label">Épargne</h3>
                <p class="bdg-kpi__value">{{ Money::eur($s['savings']) }}</p>
                <p class="bdg-kpi__hint">Taux d'épargne : {{ $pct($s['savingsRate']) }}</p>
            </article>

            <article class="bdg-kpi bdg-kpi--rest {{ $s['rest'] < 0 ? 'is-negative' : '' }}">
                <h3 class="bdg-kpi__label">Reste à vivre</h3>
                <p class="bdg-kpi__value">{{ Money::eur($s['rest']) }}</p>
                <p class="bdg-kpi__hint">
                    {{ $s['rest'] >= 0 ? '👍 Dans le vert' : '⚠️ Plus de sorties que d\'entrées' }}
                    @if (count($s['pending']))
                        <br>Fin de mois prévue : {{ Money::eur($s['forecastRest']) }}
                    @endif
                </p>
            </article>
        </section>

        {{-- Dépenses prévues (récurrences) --}}
        @if (count($s['pending']))
            <section class="bdg-card">
                <header class="bdg-card__head">
                    <h2 class="bdg-card__title">À venir ce mois-ci</h2>
                    <p class="bdg-card__sub">Récurrences pas encore passées : elles sont déjà comptées dans la fin de mois prévue.</p>
                </header>
                <ul class="bdg-pending">
                    @foreach ($s['pending'] as $p)
                        <li class="bdg-pending__item">
                            <span class="bdg-pending__date">{{ $p['date'] }}</span>
                            <span class="bdg-pending__label">
                                {{ $p['label'] }}
                                <small>{{ $p['category'] ?? $p['account'] }} · {{ $p['auto'] ? 'automatique' : 'à valider' }}{{ $p['isLate'] ? ' · en retard' : '' }}</small>
                            </span>
                            <span class="bdg-amount bdg-amount--{{ $p['type'] }}">{{ $p['formatted'] }}</span>
                            <button type="button" class="bdg-btn bdg-btn--ghost"
                                    wire:click="recordPending({{ $p['recurrenceId'] }}, '{{ $p['isoDate'] }}')">
                                Enregistrer
                            </button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        {{-- Depuis le début --}}
        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Depuis le début</h2>
                @if ($o['since'])
                    <p class="bdg-card__sub">Depuis le {{ $o['since'] }}</p>
                @endif
            </header>
            <dl class="bdg-overall">
                <div><dt>Revenus</dt><dd class="bdg-amount--revenu">{{ Money::eur($o['income']) }}</dd></div>
                <div><dt>Dépenses</dt><dd class="bdg-amount--depense">{{ Money::eur($o['expense']) }}</dd></div>
                <div><dt>Épargne</dt><dd class="bdg-amount--epargne">{{ Money::eur($o['savings']) }}</dd></div>
                <div>
                    <dt>Taux d'épargne</dt>
                    <dd>{{ $pct($o['savingsRate']) }}
                        <small class="{{ $o['goalReached'] ? 'is-good' : 'is-bad' }}">
                            {{ $o['goalReached'] ? '✓' : '✗' }} objectif {{ Money::percent($o['savingsGoal']) }}
                        </small>
                    </dd>
                </div>
                <div class="bdg-overall__main"><dt>Solde estimé <small>(comptes courants)</small></dt><dd>{{ Money::eur($o['estimatedBalance']) }}</dd></div>
                <div class="bdg-overall__main"><dt>Épargne totale</dt><dd class="bdg-amount--epargne">{{ Money::eur($o['totalSavings']) }}</dd></div>
                <div class="bdg-overall__main"><dt>Patrimoine</dt><dd>{{ Money::eur($o['netWorth']) }}</dd></div>
            </dl>

            <ul class="bdg-accounts" aria-label="Soldes des comptes">
                @foreach ($o['accounts'] as $a)
                    <li class="bdg-account {{ $a['isSavings'] ? 'is-savings' : '' }}">
                        <a href="{{ $this->operationsUrl(['budget_account_id' => $a['id'], 'month' => null]) }}">
                            <span class="bdg-account__name">{{ $a['name'] }}</span>
                            <span class="bdg-account__kind">{{ $a['kindLabel'] }}</span>
                            <span class="bdg-account__balance {{ $a['balance'] < 0 ? 'is-negative' : '' }}">{{ Money::eur($a['balance']) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>

        {{-- Où part ton argent --}}
        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Où part ton argent</h2>
                <p class="bdg-card__sub">Clique sur une catégorie pour voir ses opérations.</p>
            </header>

            <div class="bdg-cats" role="table" aria-label="Dépenses par catégorie">
                <div class="bdg-cats__row bdg-cats__row--head" role="row">
                    <span role="columnheader">Catégorie</span>
                    <span role="columnheader">Dépensé / budget</span>
                    <span role="columnheader">Reste</span>
                    <span role="columnheader">Moy. / mois</span>
                    <span role="columnheader">Année</span>
                </div>
                @forelse ($expenseRows as $c)
                    <div class="bdg-cats__row is-{{ $c['status'] }}" role="row">
                        <span class="bdg-cats__name" role="cell">
                            <a href="{{ $this->operationsUrl(['budget_category_id' => $c['id'] ?? 'none', 'type' => 'depense']) }}" class="bdg-cats__link">
                                <span aria-hidden="true">{{ $c['icon'] }}</span> {{ $c['name'] }}
                            </a>
                        </span>
                        <span class="bdg-cats__progress" role="cell">
                            <span class="bdg-cats__figures">
                                <strong>{{ Money::eur($c['spent']) }}</strong>
                                @if ($c['budget'] !== null)
                                    / {{ Money::eur($c['budget'], decimals: 0) }}
                                    <span class="bdg-cats__pct">{{ $pct($c['ratio']) }}</span>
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
                        <span class="bdg-cats__avg" role="cell"><span class="bdg-cats__mobile-label">Moy. </span>{{ Money::eur($c['average']) }}</span>
                        <span class="bdg-cats__year" role="cell"><span class="bdg-cats__mobile-label">Année </span>{{ Money::eur($c['yearTotal']) }}</span>
                    </div>
                @empty
                    <p class="bdg-empty">Aucune catégorie de dépense.</p>
                @endforelse
            </div>
        </section>

        {{-- Graphiques --}}
        <div class="bdg-charts">
            @livewire(BudgetMonthlyChart::class, ['month' => $s['month']], key('monthly-' . $s['month']))
            @livewire(BudgetCategoryChart::class, ['month' => $s['month']], key('categories-' . $s['month']))
        </div>

        {{-- Tableau mois par mois (sert aussi de version texte du graphique) --}}
        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Mois par mois</h2>
            </header>
            <div class="bdg-table-wrap">
                <table class="bdg-table">
                    <thead>
                        <tr>
                            <th scope="col">Mois</th>
                            <th scope="col">Revenus</th>
                            <th scope="col">Dépenses</th>
                            <th scope="col">Épargne</th>
                            <th scope="col">Reste</th>
                            <th scope="col">Reste cumulé</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_reverse($this->series) as $m)
                            <tr @if ($m['month'] === $s['month']) class="is-current" aria-current="true" @endif>
                                <th scope="row"><a href="{{ request()->url() }}?month={{ $m['month'] }}">{{ ucfirst($m['label']) }}</a></th>
                                <td class="bdg-amount--revenu">{{ Money::eur($m['income']) }}</td>
                                <td class="bdg-amount--depense">{{ Money::eur($m['expense']) }}</td>
                                <td class="bdg-amount--epargne">{{ Money::eur($m['savings']) }}</td>
                                <td class="{{ $m['rest'] < 0 ? 'is-bad' : '' }}">{{ Money::eur($m['rest']) }}</td>
                                <td class="{{ $m['cumulativeRest'] < 0 ? 'is-bad' : '' }}">{{ Money::eur($m['cumulativeRest']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
