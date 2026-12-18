<x-filament-panels::page>
    <div class="bdg">
        <nav class="bdg-month" aria-label="Choisir l'année">
            <a href="{{ request()->url() }}?year={{ $this->year - 1 }}" class="bdg-month__arrow" aria-label="Année précédente">‹</a>
            <label class="bdg-sr" for="bdg-year-select">Année affichée</label>
            <select id="bdg-year-select" class="bdg-month__select" onchange="window.location.href = '{{ request()->url() }}?year=' + this.value">
                @foreach ($this->years as $y)
                    <option value="{{ $y }}" @selected($y === $this->year)>{{ $y }}</option>
                @endforeach
            </select>
            <a href="{{ request()->url() }}?year={{ $this->year + 1 }}" class="bdg-month__arrow" aria-label="Année suivante">›</a>
        </nav>

        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Dépenses par catégorie</h2>
                <p class="bdg-card__sub">
                    Moyenne sur {{ $this->expenses['elapsed'] }} mois écoulé(s) ·
                    <span class="bdg-legend is-warn">≥ 80 % du budget</span>
                    <span class="bdg-legend is-over">▲ budget dépassé</span>
                </p>
            </header>
            @include('filament.pages.budget.partials.matrix', ['matrix' => $this->expenses, 'withBudget' => true, 'caption' => 'Dépenses par catégorie et par mois'])
        </section>

        <section class="bdg-card">
            <header class="bdg-card__head">
                <h2 class="bdg-card__title">Revenus par catégorie</h2>
            </header>
            @include('filament.pages.budget.partials.matrix', ['matrix' => $this->incomes, 'withBudget' => false, 'caption' => 'Revenus par catégorie et par mois'])
        </section>
    </div>
</x-filament-panels::page>
