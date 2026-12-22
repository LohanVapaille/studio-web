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

        get selectedCategory() {
            return this.categories.find((c) => String(c.id) === String(this.categoryId)) || null;
        },

        /** « Transport : 74 € / 210 € ce mois · il restera 111 € » */
        get liveLine() {
            const c = this.selectedCategory;
            if (this.type !== "depense" || !c || !c.budget) return "";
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
            if (!c || !c.budget || this.projectId) return false;
            const spent = this.summary.spentByCategory?.[c.id] ?? 0;
            return spent + (this.parsedAmount > 0 ? this.parsedAmount : 0) > c.budget;
        },

        init() {
            // Le résumé suit le mois de la date choisie
            this.$watch("date", (value) => {
                if (value && value.slice(0, 7) !== this.summary.month) this.refresh(value.slice(0, 7));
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
            if (value === "virement") {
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
                this.showToast(`${data.transaction.label} · ${data.transaction.formatted} ajouté`, data.transaction.id);

                // On garde le type et la date pour enchaîner
                this.amount = "";
                this.label = "";
                this.categoryId = "";
                this.note = "";
                this.noteOpen = false;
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
