{{-- Tableau catégories × mois. $matrix (BudgetSummaryService::categoryMatrix), $withBudget (bool), $caption, $selected (mois « Y-m » mis en avant, optionnel) --}}
@php use App\Support\Money; @endphp
<div class="bdg-table-wrap">
    <table class="bdg-table bdg-matrix">
        <caption class="bdg-sr">{{ $caption }}</caption>
        <thead>
            <tr>
                <th scope="col">Catégorie</th>
                @foreach ($matrix['months'] as $m)
                    <th scope="col" @if (($selected ?? null) === $m['month']) class="is-selected" aria-current="true" @endif>
                        <a href="{{ request()->url() }}?month={{ $m['month'] }}">{{ $m['label'] }}</a>
                    </th>
                @endforeach
                <th scope="col">Total</th>
                <th scope="col">Moy. / mois</th>
                @if ($withBudget)
                    <th scope="col">Budget</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($matrix['rows'] as $row)
                <tr>
                    <th scope="row"><span aria-hidden="true">{{ $row['icon'] }}</span> {{ $row['name'] }}</th>
                    @foreach ($matrix['months'] as $m)
                        @php
                            $value = $row['values'][$m['month']];
                            $ratio = $withBudget && $row['budget'] ? $value / $row['budget'] : null;
                            $state = $ratio === null ? '' : ($ratio > 1 ? 'is-over' : ($ratio >= 0.8 ? 'is-warn' : ''));
                        @endphp
                        <td class="{{ $state }} {{ $value == 0 ? 'is-zero' : '' }}">
                            {{ $value == 0 ? '·' : Money::eur($value, decimals: 0) }}
                            @if ($state === 'is-over')
                                <span class="bdg-matrix__flag" title="Budget dépassé">▲<span class="bdg-sr"> budget dépassé</span></span>
                            @endif
                        </td>
                    @endforeach
                    <td class="bdg-matrix__total">{{ Money::eur($row['total']) }}</td>
                    <td>{{ Money::eur($row['average']) }}</td>
                    @if ($withBudget)
                        <td>{{ $row['budget'] !== null ? Money::eur($row['budget'], decimals: 0) : '—' }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ 15 + ($withBudget ? 1 : 0) }}" class="bdg-empty">Aucune donnée pour cette année.</td></tr>
            @endforelse
        </tbody>
        @if (count($matrix['rows']))
            <tfoot>
                <tr>
                    <th scope="row">Total</th>
                    @foreach ($matrix['months'] as $m)
                        <td>{{ $matrix['totals'][$m['month']] == 0 ? '·' : Money::eur($matrix['totals'][$m['month']], decimals: 0) }}</td>
                    @endforeach
                    <td class="bdg-matrix__total">{{ Money::eur($matrix['total']) }}</td>
                    <td>{{ Money::eur($matrix['total'] / max(1, $matrix['elapsed'])) }}</td>
                    @if ($withBudget)
                        <td>{{ Money::eur(collect($matrix['rows'])->sum('budget'), decimals: 0) }}</td>
                    @endif
                </tr>
            </tfoot>
        @endif
    </table>
</div>
