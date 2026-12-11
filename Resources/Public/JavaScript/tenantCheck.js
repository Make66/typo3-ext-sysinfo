/*
 * Tenant Check: full content search over all findings.
 * Filters table rows by their text (plus the panel's site), opens panels with matches,
 * hides panels without matches and collapses all again when the search is cleared.
 */
import { Collapse } from "bootstrap";

class TenantCheckSearch {
    constructor() {
        this.input = document.getElementById('tenant-check-search');
        this.result = document.getElementById('tenant-check-search-result');
        this.panels = [...document.querySelectorAll('#tenant-check-groups [data-tenant-site]')].map((panel) => ({
            panel,
            site: panel.dataset.tenantSite.toLowerCase(),
            body: panel.querySelector('.panel-collapse'),
            badge: panel.querySelector('[data-tenant-count]'),
            badgeText: panel.querySelector('[data-tenant-count]').textContent,
            rows: [...panel.querySelectorAll('tbody tr')].map((row) => ({
                row,
                text: row.textContent.replace(/\s+/g, ' ').toLowerCase(),
            })),
        }));
        if (!this.input) {
            return;
        }
        this.labelResult = this.input.dataset.labelResult;
        this.labelBadge = this.input.dataset.labelBadge;
        let timer;
        this.input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => this.filter(), 150);
        });
    }

    filter() {
        const terms = this.input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        let total = 0;
        let panelsWithHits = 0;
        this.panels.forEach((p) => {
            let hits = 0;
            p.rows.forEach((r) => {
                const haystack = p.site + ' ' + r.text;
                const match = terms.every((term) => haystack.includes(term));
                r.row.hidden = !match;
                if (match) hits++;
            });
            total += hits;
            const collapse = Collapse.getOrCreateInstance(p.body, { toggle: false });
            if (terms.length === 0) {
                p.panel.hidden = false;
                p.badge.textContent = p.badgeText;
                collapse.hide();
                return;
            }
            p.panel.hidden = hits === 0;
            p.badge.textContent = this.format(this.labelBadge, hits, p.rows.length);
            if (hits > 0) {
                panelsWithHits++;
                collapse.show();
            }
        });
        this.result.textContent = terms.length === 0
            ? ''
            : this.format(this.labelResult, total, panelsWithHits);
    }

    // replaces %1$s, %2$s, … like sprintf in the language files
    format(label, ...values) {
        return label.replace(/%(\d+)\$s/g, (m, i) => String(values[i - 1] ?? ''));
    }
}

new TenantCheckSearch();
