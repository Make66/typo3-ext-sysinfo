import AjaxRequest from "@typo3/core/ajax/ajax-request.js";

const MAX_PARALLEL = 6;

class SysinfoCheckSites {
    constructor() {
        const table = document.getElementById('sysinfo-check-domains');
        if (!table) {
            return;
        }
        const sites = JSON.parse(table.dataset.sites || '[]');
        const checks = JSON.parse(table.dataset.checks || '{}');
        this.template = {
            ok: document.getElementById('sysinfo-icon-ok'),
            warning: document.getElementById('sysinfo-icon-warning'),
            error: document.getElementById('sysinfo-icon-error'),
        };
        this.queue = [];
        sites.forEach((site) => {
            Object.keys(checks).forEach((type) => this.queue.push([site.site, type]));
        });
        for (let i = 0; i < MAX_PARALLEL; i++) {
            this.next();
        }
    }

    next() {
        const job = this.queue.shift();
        if (job) {
            this.check(...job).finally(() => this.next());
        }
    }

    check(site, type) {
        return new AjaxRequest(TYPO3.settings.ajaxUrls.sysinfo_curl)
            .withQueryArguments({site: site, type: type})
            .get()
            .then(async (response) => {
                const data = await response.resolve('application/json');
                this.show(site, type, data.result.status, data.result.message);
            })
            .catch(() => this.show(site, type, 'error', ''));
    }

    show(site, type, status, message) {
        const cell = document.getElementById(type + '-' + site);
        const template = this.template[status] || this.template.error;
        if (!cell || !template) {
            return;
        }
        const content = template.content.cloneNode(true);
        if (message) {
            const text = document.createElement('span');
            text.className = 'visually-hidden';
            text.textContent = message;
            content.append(text);
            cell.title = message;
        }
        cell.replaceChildren(content);
    }
}

export default new SysinfoCheckSites();
