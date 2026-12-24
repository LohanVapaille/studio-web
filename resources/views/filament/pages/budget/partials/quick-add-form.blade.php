{{--
    Formulaire d'ajout rapide (Alpine : resources/js/admin/budget.js → budgetQuickAdd).
    Utilisé par la page /admin/budget/ajouter et par la modale du bouton « + ».
    Variables : $idPrefix (ids uniques), $autofocus (bool)
--}}
<form class="bqa" x-on:submit.prevent="submit()" novalidate
      :style="`--bqa-accent: var(--bqa-${type}); --bqa-accent-ink: var(--bqa-${type}-ink)`">

    {{-- Mini résumé du mois --}}
    <div class="bqa-summary" aria-live="polite">
        <div class="bqa-summary__top">
            <span class="bqa-summary__month" x-text="summary.label"></span>
            <span class="bqa-summary__spent">
                <strong x-text="eur(summary.expense)"></strong>
                <template x-if="summary.budget > 0"><span x-text="' / ' + eur(summary.budget, 0)"></span></template>
            </span>
        </div>
        <span class="bqa-summary__bar" role="presentation" x-show="summary.budget > 0">
            <span :class="'is-' + budgetStatus(summary.expense, summary.budget)"
                  :style="`width: ${Math.min(100, summary.expense / summary.budget * 100)}%`"></span>
        </span>
        <dl class="bqa-summary__figures">
            <div><dt>Revenus</dt><dd class="bqa-ink--revenu" x-text="eur(summary.income)"></dd></div>
            <div><dt>Épargne</dt><dd class="bqa-ink--virement" x-text="eur(summary.savings)"></dd></div>
            <div><dt>Reste</dt><dd :class="summary.rest < 0 ? 'bqa-ink--depense' : 'bqa-ink--rest'" x-text="eur(summary.rest)"></dd></div>
        </dl>
    </div>

    {{-- Type --}}
    <div class="bqa-segmented" role="group" aria-label="Type d'opération">
        <template x-for="t in types" :key="t.value">
            <button type="button" class="bqa-segmented__btn" :class="{ 'is-active': type === t.value }"
                    :aria-pressed="type === t.value" x-on:click="setType(t.value)" x-text="t.label"></button>
        </template>
    </div>

    {{-- Montant --}}
    <div class="bqa-amount">
        <label class="bqa-label" for="{{ $idPrefix }}-amount">Montant</label>
        <div class="bqa-amount__field">
            <input id="{{ $idPrefix }}-amount" x-ref="amount" type="text" inputmode="decimal" autocomplete="off"
                   placeholder="0,00" x-model="amount" @if ($autofocus) x-init="$nextTick(() => $el.focus())" @endif
                   :aria-invalid="!!errors.amount" aria-describedby="{{ $idPrefix }}-amount-error">
            <span aria-hidden="true">€</span>
        </div>
        <p id="{{ $idPrefix }}-amount-error" class="bqa-error" x-show="errors.amount" x-text="errors.amount"></p>
    </div>

    {{-- Libellé --}}
    <div class="bqa-field">
        <label class="bqa-label" for="{{ $idPrefix }}-label">Libellé</label>
        <input id="{{ $idPrefix }}-label" class="bqa-input" type="text" x-model="label" maxlength="255"
               list="{{ $idPrefix }}-labels" autocomplete="off" x-on:input="applySuggestion()" x-on:change="applySuggestion()"
               :aria-invalid="!!errors.label" placeholder="Essence, Kebab, Salaire…">
        <datalist id="{{ $idPrefix }}-labels">
            <template x-for="s in (suggestions[type] || [])" :key="s.label">
                <option :value="s.label"></option>
            </template>
        </datalist>
        <div class="bqa-chips" x-show="topSuggestions.length" role="group" aria-label="Libellés fréquents">
            <template x-for="s in topSuggestions" :key="s.label">
                <button type="button" class="bqa-chip" :aria-pressed="label === s.label"
                        x-on:click="pickSuggestion(s)" x-text="s.label"></button>
            </template>
        </div>
        <p class="bqa-error" x-show="errors.label" x-text="errors.label"></p>
    </div>

    {{-- Catégorie (pas pour un virement) --}}
    <div class="bqa-field" x-show="type !== 'virement'">
        <label class="bqa-label" for="{{ $idPrefix }}-category">Catégorie</label>
        <select id="{{ $idPrefix }}-category" class="bqa-input" x-model="categoryId">
            <option value="">Sans catégorie</option>
            <template x-for="c in filteredCategories" :key="c.id">
                <option :value="String(c.id)" x-text="(c.icon ? c.icon + ' ' : '') + c.name" :selected="String(c.id) === categoryId"></option>
            </template>
        </select>
        <p class="bqa-live" x-show="liveLine" x-text="liveLine" :class="{ 'is-over': liveOver }" aria-live="polite"></p>
        <p class="bqa-error" x-show="errors.budget_category_id" x-text="errors.budget_category_id"></p>
    </div>

    {{-- Avance pour quelqu'un (hors budget) : dépense payée pour un proche, ou son remboursement --}}
    <div class="bqa-field" x-show="type !== 'virement'">
        <button type="button" class="bqa-link" x-show="!advanceOpen && !paidByOpen" x-on:click="openAdvance()"
                x-text="type === 'revenu' ? '↩ Remboursement d\'une avance' : '↪ Payé pour quelqu\'un (hors budget)'"></button>
        <button type="button" class="bqa-link" x-show="type === 'depense' && !advanceOpen && !paidByOpen && owing.length" x-on:click="openPaidBy()">
            🤝 Payé par quelqu'un qui te devait (remboursement en nature)
        </button>

        {{-- Remboursement en nature : la dépense compte dans ton budget, sa dette baisse d'autant, pas de mouvement d'argent --}}
        <div x-show="paidByOpen">
            <span class="bqa-label" id="{{ $idPrefix }}-paidby-label">Payé par</span>
            <div class="bqa-chips" role="group" aria-labelledby="{{ $idPrefix }}-paidby-label">
                <template x-for="p in owing" :key="p.name">
                    <button type="button" class="bqa-chip" :class="{ 'is-active': paidBy === p.name }" :aria-pressed="paidBy === p.name"
                            x-on:click="pickPayer(p)" x-text="p.name + ' · te doit ' + eur(p.balance)"></button>
                </template>
            </div>
            <p class="bqa-live" :class="{ 'is-over': paidByOver }" x-text="paidByLine"></p>
            <button type="button" class="bqa-link" x-on:click="paidByOpen = false; paidBy = ''">Ce n'est pas un remboursement en nature</button>
            <p class="bqa-error" x-show="errors.paid_by" x-text="errors.paid_by"></p>
        </div>
        <div x-show="advanceOpen">
            <label class="bqa-label" for="{{ $idPrefix }}-advance" x-text="type === 'revenu' ? 'Remboursé par' : 'Avancé pour'"></label>
            <input id="{{ $idPrefix }}-advance" x-ref="advance" class="bqa-input" type="text" x-model="advanceFor"
                   :maxlength="type === 'revenu' ? 100 : 500"
                   :list="type === 'revenu' ? '{{ $idPrefix }}-people' : null" autocomplete="off"
                   :placeholder="type === 'revenu' ? 'Prénom' : 'Prénom, ou plusieurs : Léa, Tom, Max'">
            <datalist id="{{ $idPrefix }}-people">
                <template x-for="name in advancePeople" :key="name"><option :value="name"></option></template>
            </datalist>
            {{-- Dépense : prénoms déjà connus à cocher, puis ta part (le reste est avancé à parts égales) --}}
            <div class="bqa-chips" x-show="type === 'depense' && advancePeople.length" role="group" aria-label="Personnes déjà connues">
                <template x-for="name in advancePeople.slice(0, 10)" :key="name">
                    <button type="button" class="bqa-chip" :class="{ 'is-active': hasName(name) }" :aria-pressed="hasName(name)"
                            x-on:click="toggleName(name)" x-text="name"></button>
                </template>
            </div>
            <div x-show="type === 'depense' && advanceNames.length">
                <label class="bqa-label" for="{{ $idPrefix }}-share">Ta part (dans ton budget)</label>
                <input id="{{ $idPrefix }}-share" class="bqa-input" type="text" inputmode="decimal" autocomplete="off" x-model="myShare"
                       placeholder="0,00 €" :aria-invalid="!!errors.my_share">
                <div class="bqa-chips">
                    <button type="button" class="bqa-chip" x-show="equalShare > 0" :aria-pressed="parsedShare === equalShare"
                            x-on:click="myShare = String(equalShare).replace('.', ',')"
                            x-text="'Part égale à ' + (advanceNames.length + 1) + ' : ' + eur(equalShare)"></button>
                    <button type="button" class="bqa-chip" :aria-pressed="myShare.trim() === ''" x-on:click="myShare = ''">Rien pour moi</button>
                </div>
                <p class="bqa-error" x-show="errors.my_share" x-text="errors.my_share"></p>
            </div>
            <div class="bqa-chips" x-show="type === 'revenu' && owing.length" role="group" aria-label="Qui te doit de l'argent">
                <template x-for="p in owing" :key="p.name">
                    <button type="button" class="bqa-chip" :aria-pressed="advanceFor === p.name"
                            x-on:click="pickDebtor(p)" x-text="p.name + ' · ' + eur(p.balance)"></button>
                </template>
            </div>
            <p class="bqa-live" x-text="advanceLine"></p>
            <button type="button" class="bqa-link" x-on:click="advanceOpen = false; advanceFor = ''; myShare = ''">Ce n'est pas une avance</button>
            <p class="bqa-error" x-show="errors.advance_for" x-text="errors.advance_for"></p>
        </div>
    </div>

    {{-- Projet (voyage…) : facultatif, seulement s'il y en a en cours. On le garde d'un ajout à l'autre. --}}
    <div class="bqa-field" x-show="projects.length">
        <label class="bqa-label" for="{{ $idPrefix }}-project">Projet</label>
        <select id="{{ $idPrefix }}-project" class="bqa-input" x-model="projectId">
            <option value="">Aucun</option>
            <template x-for="p in projects" :key="p.id">
                <option :value="String(p.id)" x-text="(p.icon ? p.icon + ' ' : '') + p.name" :selected="String(p.id) === projectId"></option>
            </template>
        </select>
        <p class="bqa-error" x-show="errors.budget_project_id" x-text="errors.budget_project_id"></p>
    </div>

    {{-- Compte(s) --}}
    <div class="bqa-field">
        <span class="bqa-label" id="{{ $idPrefix }}-account-label" x-text="type === 'virement' ? 'Depuis' : 'Compte'"></span>
        <div class="bqa-chips" role="group" aria-labelledby="{{ $idPrefix }}-account-label">
            <template x-for="a in accounts" :key="a.id">
                <button type="button" class="bqa-chip" :class="{ 'is-active': accountId === a.id }" :aria-pressed="accountId === a.id"
                        x-on:click="accountId = a.id" x-text="a.name"></button>
            </template>
        </div>
        <p class="bqa-error" x-show="errors.budget_account_id" x-text="errors.budget_account_id"></p>
    </div>

    <div class="bqa-field" x-show="type === 'virement'">
        <span class="bqa-label" id="{{ $idPrefix }}-to-label">Vers</span>
        <div class="bqa-chips" role="group" aria-labelledby="{{ $idPrefix }}-to-label">
            <template x-for="a in accounts" :key="a.id">
                <button type="button" class="bqa-chip" :class="{ 'is-active': toAccountId === a.id }" :aria-pressed="toAccountId === a.id"
                        :disabled="accountId === a.id" x-on:click="toAccountId = a.id" x-text="a.name"></button>
            </template>
        </div>
        <p class="bqa-error" x-show="errors.to_budget_account_id" x-text="errors.to_budget_account_id"></p>
    </div>

    {{-- Date --}}
    <div class="bqa-field">
        <span class="bqa-label" id="{{ $idPrefix }}-date-label">Date</span>
        <div class="bqa-chips" role="group" aria-labelledby="{{ $idPrefix }}-date-label">
            <button type="button" class="bqa-chip" :class="{ 'is-active': date === today }" :aria-pressed="date === today" x-on:click="date = today">Aujourd'hui</button>
            <button type="button" class="bqa-chip" :class="{ 'is-active': date === yesterday }" :aria-pressed="date === yesterday" x-on:click="date = yesterday">Hier</button>
            <label class="bqa-chip bqa-chip--date" :class="{ 'is-active': date !== today && date !== yesterday }">
                <span class="bqa-sr">Autre date</span>
                <input type="date" x-model="date" :max="maxDate">
            </label>
        </div>
        <p class="bqa-error" x-show="errors.date" x-text="errors.date"></p>
    </div>

    {{-- Note --}}
    <div class="bqa-field">
        <button type="button" class="bqa-link" x-show="!noteOpen" x-on:click="noteOpen = true; $nextTick(() => $refs.note.focus())">+ Ajouter une note</button>
        <div x-show="noteOpen">
            <label class="bqa-label" for="{{ $idPrefix }}-note">Note</label>
            <textarea id="{{ $idPrefix }}-note" x-ref="note" class="bqa-input" rows="2" x-model="note" maxlength="2000"></textarea>
        </div>
    </div>

    <p class="bqa-error" x-show="errors._global" x-text="errors._global"></p>

    <button type="submit" class="bqa-submit" :disabled="!canSubmit || submitting" x-text="submitting ? 'Enregistrement…' : submitLabel"></button>

    {{-- Dernières opérations --}}
    <section class="bqa-recent" aria-labelledby="{{ $idPrefix }}-recent-title">
        <h3 id="{{ $idPrefix }}-recent-title" class="bqa-recent__title">Dernières opérations</h3>
        <p class="bqa-recent__empty" x-show="!recent.length">Rien pour l'instant.</p>
        <ul>
            <template x-for="r in recent" :key="r.id">
                <li class="bqa-recent__item">
                    <span class="bqa-recent__main">
                        <span class="bqa-recent__label" x-text="r.label"></span>
                        <small x-text="r.date + ' · ' + (r.paidBy ? 'payé par ' + r.paidBy : r.advanceFor ? (r.type === 'revenu' ? 'remboursé par ' : 'avancé pour ') + r.advanceFor : (r.category || r.account || ''))"></small>
                    </span>
                    <span class="bqa-recent__amount" :class="'bqa-ink--' + r.type" x-text="r.formatted"></span>
                </li>
            </template>
        </ul>
    </section>
</form>
