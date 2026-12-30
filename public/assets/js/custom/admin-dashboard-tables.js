(function () {
    "use strict";

    // Each card keeps its own filter, page and request, so the cards stay independent.
    document.querySelectorAll("[data-dashboard-table]").forEach(function (card) {
        const results = card.querySelector("[data-table-results]");
        const status = card.querySelector("[data-table-status]");
        const retry = card.querySelector("[data-table-retry]");
        const periodLabel = card.querySelector("[data-table-period-label]");
        const form = card.querySelector("[data-table-filter]");

        let shown = {};
        let requested = shown;
        let controller = null;

        function setStatus(message, isError) {
            status.hidden = message === "";
            status.textContent = message;
            status.classList.toggle("text-danger", isError);
            status.classList.toggle("text-secondary", !isError);
        }

        function setBusy(busy) {
            results.style.opacity = busy ? "0.35" : "";
            results.setAttribute("aria-busy", busy ? "true" : "false");
        }

        async function load(query) {
            if (controller) {
                controller.abort();
            }

            const current = new AbortController();
            controller = current;
            requested = query;
            retry.hidden = true;
            setStatus("", false);
            setBusy(true);

            let message = "Unable to load this table. The previous results are still shown.";
            let canRetry = true;

            try {
                const url = new URL(card.dataset.dashboardTable, window.location.href);
                Object.entries(query).forEach(([key, value]) => url.searchParams.set(key, value));

                const response = await fetch(url, {
                    headers: { Accept: "application/json" },
                    signal: current.signal,
                });
                const body = await response.json();

                if (response.status === 422) {
                    message = body.message;
                    canRetry = false;
                }
                if (!response.ok || typeof body.html !== "string") {
                    throw new Error("Dashboard table request failed (" + response.status + ")");
                }
                if (controller !== current) {
                    return;
                }

                results.innerHTML = body.html;
                shown = query;
                if (periodLabel && body.period_label) {
                    periodLabel.textContent = body.period_label;
                }
                setBusy(false);
            } catch (error) {
                if (controller !== current) {
                    return;
                }

                console.error("Unable to update dashboard table", error);
                setBusy(false);
                setStatus(message, true);
                retry.hidden = !canRetry;
            }
        }

        card.addEventListener("click", function (event) {
            const page = event.target.closest("[data-table-page]");
            const period = event.target.closest("[data-table-period]");

            if (page && !page.hasAttribute("aria-current")) {
                load({ ...shown, page: page.dataset.tablePage });
            } else if (period) {
                load({ period: period.dataset.tablePeriod });
            }
        });

        retry.addEventListener("click", function () {
            load(requested);
        });

        if (form) {
            form.addEventListener("submit", function (event) {
                event.preventDefault();
                load(Object.fromEntries([...new FormData(form)].filter(([, value]) => value !== "")));
            });
            form.addEventListener("reset", function () {
                load({});
            });
        }
    });
})();
