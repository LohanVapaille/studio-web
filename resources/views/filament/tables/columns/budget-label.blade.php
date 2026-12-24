{{--
    Cellule « Libellé » de la liste des opérations (BudgetTransactionResource::labelCell) :
    le libellé, puis la note, le remboursement en nature, ou le détail repliable d'une dépense partagée.
--}}
@php($cell = \App\Filament\Resources\BudgetTransactions\BudgetTransactionResource::labelCell($getRecord(), $getLivewire()))

<div class="bdg-label">
    <span class="bdg-label__title">{{ $cell['label'] }}</span>

    @if ($cell['settledBy'])
        <span class="bdg-label__sub">🤝 Payé par {{ $cell['settledBy'] }} pour te rembourser · aucun mouvement sur ton compte</span>
    @endif

    @if ($cell['split'])
        <details class="bdg-split">
            <summary>{{ $cell['split']['summary'] }}</summary>
            <ul>
                @foreach ($cell['split']['lines'] as $line)
                    <li @class(['bdg-split__line', 'is-repaid' => $line['repaid'], 'is-me' => $line['isMe']])>
                        <span class="bdg-split__name">{{ $line['name'] }}</span>
                        <span class="bdg-split__amount">{{ $line['amount'] }}</span>
                        <span class="bdg-split__status">{{ $line['status'] }}</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($cell['note'])
        <span class="bdg-label__sub">{{ \Illuminate\Support\Str::limit($cell['note'], 70) }}</span>
    @endif
</div>
