// Budget perso (back-office) : composant Alpine de l'ajout rapide.
// Alpine est fourni par Filament / Livewire : on s'enregistre à son démarrage.

const TYPES = [
    { value: "depense", label: "Dépense", submit: "Ajouter la dépense" },
    { value: "revenu", label: "Revenu", submit: "Ajouter le revenu" },
    { value: "virement", label: "Virement", submit: "Ajouter le virement" },
];

const euros = (value, decimals = 2) =>
    new Intl.NumberFormat("fr-FR", {
        style: "currency",
        currency: "EUR",
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(value || 0);

/** « 12,50 », « 1 200 », « 3.5 » → nombre, sinon NaN */
const parseAmount = (input) => {
    const clean = String(input ?? "")
        .replace(/[\s\u00a0\u202f€]/g, "")
        .replace(",", ".");
    return clean === "" || !/^\d*\.?\d*$/.test(clean) ? NaN : parseFloat(clean);
};

const isoDate = (date) => {
    const d = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return d.toISOString().slice(0, 10);
};

const csrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.content ?? "";

function budgetQuickAdd(initial, endpoints, options = {}) {
    return {
        types: TYPES,
        modal: !!options.modal,
        open: false,

        // Données de référence
        categories: initial.categories,
        accounts: initial.accounts,
        projects: initial.projects || [],
        advancePeople: initial.advancePeople || [],
        advances: initial.advances || { owed: 0, people: [] },
        defaultAccountId: initial.defaultAccountId,
        defaultSavingsAccountId: initial.defaultSavingsAccountId,
        suggestions: initial.suggestions,
        summary: initial.summary,
        recent: initial.recent,
        today: initial.today,

        // Formulaire
        type: "depense",
        amount: "",
        label: "",
        categoryId: "",
        projectId: "",
        advanceFor: "",
        advanceOpen: false,
        myShare: "",
        paidBy: "",
        paidByOpen: false,
        accountId: initial.defaultAccountId,
        toAccountId: initial.defaultSavingsAccountId,
        date: initial.today,
        note: "",
        noteOpen: false,

        submitting: false,
        errors: {},
        toast: { visible: false, message: "", undoId: null, timer: null },

        get yesterday() {
            const d = new Date(this.today + "T12:00:00");
            d.setDate(d.getDate() - 1);
            return isoDate(d);
        },

        // Jusqu'à 1 an dans le futur (une échéance anticipée reste possible)
        get maxDate() {
            const d = new Date(this.today + "T12:00:00");
            d.setFullYear(d.getFullYear() + 1);
            return isoDate(d);
        },

        get filteredCategories() {
            return this.categories.filter((c) => c.type === this.type);
        },

        get topSuggestions() {
            return (this.suggestions[this.type] || []).slice(0, 8);
        },

        get parsedAmount() {
            return parseAmount(this.amount);
        },

        get canSubmit() {
            const base = this.parsedAmount > 0 && this.label.trim() !== "" && !!this.date && !!this.accountId;
            if (this.type !== "virement") return base;
            return base && !!this.toAccountId && this.toAccountId !== this.accountId;
        },

        get submitLabel() {
            return TYPES.find((t) => t.value === this.type).submit;
        },

        /** Personnes qui te doivent encore de l'argent (raccourcis du remboursement) */
        get owing() {
            return this.advances.people.filter((p) => p.balance > 0);
        },

        /** « Léa, Tom » → ['Léa', 'Tom'] (une dépense peut être partagée entre plusieurs personnes) */
        get advanceNames() {
            const seen = new Set();
            return this.advanceFor
                .split(/[,;]+/)
                .map((n) => n.trim().replace(/\s+/g, " "))
                .filter((n) => n && !seen.has(n.toLowerCase()) && seen.add(n.toLowerCase()));
        },

        /** Part égale de chacun, toi compris : 47,18 € à 5 → 9,44 € */
        get equalShare() {
            const n = this.advanceNames.length;
            return this.parsedAmount > 0 && n ? Math.round((this.parsedAmount / (n + 1)) * 100) / 100 : 0;
        },

        get parsedShare() {
            return this.myShare.trim() === "" ? 0 : parseAmount(this.myShare);
        },

        /** Chips des prénoms connus : un clic ajoute / retire la personne du partage */
        toggleName(name) {
            const names = this.advanceNames;
            const i = names.findIndex((n) => n.toLowerCase() === name.toLowerCase());
            if (i >= 0) names.splice(i, 1);
            else names.push(name);
            this.advanceFor = names.join(", ");
        },

        hasName(name) {
            return this.advanceNames.some((n) => n.toLowerCase() === name.toLowerCase());
        },

        get advanceLine() {
            if (this.type === "depense") return this.splitLine;
            const name = this.advanceFor.trim();
            if (!name) return "Ni dépense ni revenu : ça ne compte pas dans ton budget, seulement dans le solde du compte.";
            const p = this.advances.people.find((x) => x.name.toLowerCase() === name.toLowerCase());
            const owed = p ? p.balance : 0;
            const amount = this.parsedAmount > 0 ? this.parsedAmount : 0;
            const after = this.type === "revenu" ? owed - amount : owed + amount;
            if (this.type === "revenu") {
                return after > 0.004 ? `${name} te devra encore ${euros(after)}` : after < -0.004 ? `${name} t'aura rendu ${euros(-after)} de trop` : `${name} ne te devra plus rien`;
            }
            return `Hors budget · ${name} te devra ${euros(after)}`;
        },

        /** « Ta part 9,44 € dans le budget · 9,44 € avancés à Léa, Tom, Max et Zoé (37,74 €) » */
        get splitLine() {
            const names = this.advanceNames;
            if (!names.length) return "Ni dépense ni revenu : ça ne compte pas dans ton budget, seulement dans le solde du compte.";
            const total = this.parsedAmount > 0 ? this.parsedAmount : 0;
            const mine = this.parsedShare;
            if (!total) return `Avance pour ${names.join(", ")}`;
            if (!(mine >= 0) || mine > total) return "Ta part ne peut pas dépasser le montant total.";
            const advanced = Math.round((total - mine) * 100) / 100;
            const who = names.length > 1 ? `${names.slice(0, -1).join(", ")} et ${names[names.length - 1]}` : names[0];
            const each = names.length > 1 ? `${euros(advanced / names.length)} avancés à chacun (${euros(advanced)})` : `${euros(advanced)} avancés`;
            return mine > 0
                ? `Ta part ${euros(mine)} dans le budget · ${each} : ${who}`
                : `Tout est avancé, hors budget · ${each} : ${who}`;
        },

        /** Ce que doit encore la personne qui a payé (remboursement en nature) */
        get payerOwes() {
            const p = this.advances.people.find((x) => x.name === this.paidBy);
            return p ? p.balance : 0;
        },

        get paidByOver() {
            return !!this.paidBy && this.parsedAmount > this.payerOwes + 0.001;
        },

        get paidByLine() {
            if (!this.paidBy) return "Choisis qui t'a payé ça. Ça compte dans ton budget, sa dette baisse d'autant, et rien ne bouge sur ton compte.";
            const amount = this.parsedAmount > 0 ? this.parsedAmount : 0;
            if (this.paidByOver) return `${this.paidBy} ne te doit que ${euros(this.payerOwes)} : pour le reste, saisis une dépense à part.`;
            const left = Math.round((this.payerOwes - amount) * 100) / 100;
            return `Dans ton budget · aucun mouvement sur ton compte · ${this.paidBy} ${left > 0 ? `te devra encore ${euros(left)}` : "ne te devra plus rien"}`;
        },

        get selectedCategory() {
            return this.categories.find((c) => String(c.id) === String(this.categoryId)) || null;
        },

        /** « Transport : 74 € / 210 € ce mois · il restera 111 € » */
        get liveLine() {
            const c = this.selectedCategory;
            if (this.type !== "depense" || !c || !c.budget) return "";
            if (this.advanceFor.trim()) return "";
            if (this.projectId) return `Rattachée à un projet : hors budget ${c.name}`;
            const spent = this.summary.spentByCategory?.[c.id] ?? 0;
            const amount = this.parsedAmount > 0 ? this.parsedAmount : 0;
            const after = c.budget - spent - amount;
            const head = `${c.name} : ${euros(spent, 0)} / ${euros(c.budget, 0)} ce mois`;
            if (!amount) return `${head} · reste ${euros(c.budget - spent)}`;
            return after >= 0
                ? `${head} · il restera ${euros(after)}`
                : `${head} · dépassé de ${euros(-after)} après celle-ci`;
        },

        get liveOver() {
            const c = this.selectedCategory;
            if (!c || !c.budget || this.projectId || this.advanceFor.trim()) return false;
            const spent = this.summary.spentByCategory?.[c.id] ?? 0;
            return spent + (this.parsedAmount > 0 ? this.parsedAmount : 0) > c.budget;
        },

        init() {
            // Le résumé suit le mois de la date choisie
            this.$watch("date", (value) => {
                if (value && value.slice(0, 7) !== this.summary.month) this.refresh(value.slice(0, 7));
            });
            // Remboursement : rattaché au projet de la dernière avance faite à cette personne
            this.$watch("advanceFor", (value) => {
                if (this.type !== "revenu") return;
                const p = this.advances.people.find((x) => x.name.toLowerCase() === value.trim().toLowerCase());
                if (p?.projectId && this.projects.some((x) => x.id === p.projectId)) this.projectId = String(p.projectId);
            });
            // Un compte ne peut pas être à la fois source et destination
            this.$watch("accountId", (value) => {
                if (this.type === "virement" && value === this.toAccountId) {
                    this.toAccountId = this.accounts.find((a) => a.id !== value)?.id ?? null;
                }
            });
        },

        eur: euros,

        budgetStatus(spent, budget) {
            const ratio = budget ? spent / budget : 0;
            return ratio > 1 ? "over" : ratio >= 0.8 ? "warn" : "ok";
        },

        setType(value) {
            if (this.type === value) return;
            this.type = value;
            this.categoryId = "";
            this.errors = {};
            if (value !== "depense") {
                this.paidByOpen = false;
                this.paidBy = "";
            }
            if (value === "virement") {
                this.advanceOpen = false;
                this.advanceFor = "";
                this.accountId = this.defaultAccountId;
                this.toAccountId = this.defaultSavingsAccountId ?? this.accounts.find((a) => a.id !== this.accountId)?.id;
            } else {
                this.accountId = this.defaultAccountId;
            }
            this.applySuggestion();
            this.focusAmount();
        },

        pickSuggestion(s) {
            this.label = s.label;
            this.applySuggestion();
            this.focusAmount();
        },

        /** Libellé connu → catégorie et compte de la dernière utilisation */
        applySuggestion() {
            const key = this.label.trim().toLowerCase();
            if (!key) return;
            const s = (this.suggestions[this.type] || []).find((x) => x.label.toLowerCase() === key);
            if (!s) return;
            if (this.type !== "virement") this.categoryId = s.categoryId ? String(s.categoryId) : "";
            if (s.accountId && this.accounts.some((a) => a.id === s.accountId)) this.accountId = s.accountId;
            if (this.type === "virement" && s.toAccountId && this.accounts.some((a) => a.id === s.toAccountId)) {
                this.toAccountId = s.toAccountId;
            }
        },

        openPaidBy() {
            this.paidByOpen = true;
            this.advanceOpen = false;
            this.advanceFor = "";
            if (this.owing.length === 1) this.pickPayer(this.owing[0]);
        },

        /** La personne qui a payé, et ce qu'elle te doit si le montant est vide */
        pickPayer(p) {
            this.paidBy = p.name;
            if (!(this.parsedAmount > 0)) this.amount = String(p.balance).replace(".", ",");
            this.focusAmount();
        },

        openAdvance() {
            this.paidByOpen = false;
            this.paidBy = "";
            this.advanceOpen = true;
            this.$nextTick(() => this.$refs.advance?.focus());
        },

        /** Remboursement : la personne, et ce qu'elle doit si le montant est vide */
        pickDebtor(p) {
            this.advanceFor = p.name;
            if (!(this.parsedAmount > 0)) this.amount = String(p.balance).replace(".", ",");
            if (!this.label.trim()) this.label = `Remboursement ${p.name}`;
        },

        focusAmount() {
            this.$nextTick(() => this.$refs.amount?.focus());
        },

        openModal() {
            this.open = true;
            this.focusAmount();
        },

        close() {
            this.open = false;
            this.$nextTick(() => this.$refs.fab?.focus());
        },

        async request(url, method, body) {
            const response = await fetch(url, {
                method,
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": csrfToken(),
                    "X-Requested-With": "XMLHttpRequest",
                },
                credentials: "same-origin",
                body: body ? JSON.stringify(body) : undefined,
            });
            const data = await response.json().catch(() => ({}));
            return { ok: response.ok, status: response.status, data };
        },

        applyLive(data) {
            if (data.summary) this.summary = data.summary;
            if (data.recent) this.recent = data.recent;
            if (data.suggestions) this.suggestions = data.suggestions;
            if (data.advances) this.advances = data.advances;
            if (data.advancePeople) this.advancePeople = data.advancePeople;
        },

        async refresh(month) {
            const url = new URL(endpoints.state, window.location.origin);
            url.searchParams.set("month", month);
            const { ok, data } = await this.request(url.toString(), "GET");
            if (ok) this.applyLive(data);
        },

        async submit() {
            if (!this.canSubmit || this.submitting) return;
            this.submitting = true;
            this.errors = {};

            try {
                const { ok, status, data } = await this.request(endpoints.store, "POST", {
                    type: this.type,
                    amount: this.amount,
                    label: this.label,
                    budget_category_id: this.type === "virement" ? null : this.categoryId || null,
                    budget_account_id: this.accountId,
                    to_budget_account_id: this.type === "virement" ? this.toAccountId : null,
                    budget_project_id: this.projectId || null,
                    advance_for: this.type === "virement" ? null : this.advanceFor.trim() || null,
                    paid_by: this.type === "depense" && this.paidByOpen ? this.paidBy || null : null,
                    my_share: this.type === "depense" && this.advanceNames.length && this.myShare.trim() !== "" ? this.myShare : null,
                    date: this.date,
                    note: this.note || null,
                });

                if (status === 422) {
                    this.errors = Object.fromEntries(Object.entries(data.errors || {}).map(([k, v]) => [k, v[0]]));
                    return;
                }
                if (!ok) {
                    this.errors = { _global: status === 401 || status === 419 ? "Session expirée : recharge la page." : "Erreur, réessaie." };
                    return;
                }

                this.applyLive(data);
                // Dépense partagée : supprimer la ligne principale emporte les avances (cf. BudgetTransaction)
                this.showToast(
                    data.advanced > 0 && data.myShare > 0
                        ? `${data.transaction.label} · ${euros(data.total)} : ta part ${euros(data.myShare)}, ${euros(data.advanced)} avancés`
                        : data.transaction.paidBy
                          ? `${data.transaction.label} · ${data.transaction.formatted} payé par ${data.transaction.paidBy}`
                          : `${data.transaction.label} · ${data.transaction.formatted} ajouté`,
                    data.transaction.id,
                );

                // On garde le type et la date pour enchaîner
                this.amount = "";
                this.label = "";
                this.categoryId = "";
                this.note = "";
                this.noteOpen = false;
                this.advanceFor = "";
                this.advanceOpen = false;
                this.myShare = "";
                this.paidBy = "";
                this.paidByOpen = false;
                this.accountId = this.defaultAccountId;
                this.focusAmount();
                this.notifyPage();
            } catch (e) {
                this.errors = { _global: "Connexion impossible, réessaie." };
            } finally {
                this.submitting = false;
            }
        },

        async undo() {
            const id = this.toast.undoId;
            if (!id) return;
            this.toast.undoId = null;
            const { ok, data } = await this.request(endpoints.destroy.replace("__ID__", id), "DELETE");
            if (ok) {
                this.applyLive(data);
                this.showToast("Opération annulée", null);
                this.notifyPage();
            } else {
                this.showToast("Impossible d'annuler", null);
            }
        },

        showToast(message, undoId) {
            clearTimeout(this.toast.timer);
            this.toast = { visible: true, message, undoId, timer: null };
            this.toast.timer = setTimeout(() => (this.toast.visible = false), 6000);
        },

        /** Les composants Livewire de la page (tableau de bord, liste) se rafraîchissent. */
        notifyPage() {
            window.Livewire?.dispatch("budget-updated");
            window.dispatchEvent(new CustomEvent("budget:updated")); // vues React du budget
        },
    };
}

document.addEventListener("alpine:init", () => {
    window.Alpine.data("budgetQuickAdd", budgetQuickAdd);
});
