/**
 * Dashboard Test prototype (Super Admin).
 *
 * Every number and name in this file is fictional. The page makes no request and
 * runs no business calculation: the figures exist only so the layout can be reviewed.
 */
(function () {
    "use strict";

    const page = document.getElementById("dashboardTestPage");
    if (!page) {
        return;
    }

    const DAY_MS = 86400000;
    const AGE_LABELS = ["Under 24 hours", "24–48 hours", "Over 48 hours"];
    const LOW_SAMPLE = 30;

    /* ------------------------------------------------------------------ */
    /* Fictional dataset                                                  */
    /* ------------------------------------------------------------------ */

    const MARKETS = {
        lk: {
            name: "Sri Lanka",
            currency: "LKR",
            seed: 11,
            ordersPerDay: 140,
            averageValue: 3850,
            resellerCount: 52,
            actions: {
                bankTransfers: [7, "Oldest waiting 2 days", "high"],
                courierImports: [3, "Oldest uploaded yesterday", "high"],
                unpaidInvoices: [12, "8 supplier, 4 reseller", "medium"],
                noShipment: [9, "Oldest confirmed 3 days ago", "high"],
                failedBookings: [4, "No shipment created yet", "medium"],
                courierTickets: [6, "2 reopened by resellers", "medium"],
                approvals: [18, "Accounts and products waiting for a decision", "low"],
            },
            approvals: { approvalResellers: 5, approvalSuppliers: 2, approvalProducts: 11 },
            money: {
                supplierInvoiced: 1284500,
                supplierPending: 2316750,
                resellerInvoiced: 642300,
                resellerPending: 1118900,
                bonus: 186400,
                fines: 74250,
                noPaymentOrders: 63,
                noPaymentValue: 242550,
            },
            earnings: { service: 75, commission: 148, courier: 24, transfer: 3.2, bonus: 31, expenses: 58 },
            // Counts by age group: under 24 hours, 24-48 hours, over 48 hours.
            pipeline: {
                pending: [58, 24, 14],
                first: [19, 10, 5],
                second: [8, 8, 5],
                third: [3, 4, 5],
                hold: [4, 5, 8],
                confirmed: [49, 24, 15],
                outOfStock: [3, 4, 7],
                print: [30, 8, 3],
                printed: [21, 5, 2],
                packing: [29, 6, 1],
                dispatched: [118, 121, 163],
            },
            // [name, share of orders, return weight, average charge, active tickets]
            couriers: [
                ["Palmline Express", 0.44, 0.82, 402, 2],
                ["BlueKite Delivery", 0.33, 1.0, 388, 1],
                ["Northwind Parcel", 0.228, 1.36, 371, 3],
                ["Sunrise Couriers", 0.002, 1.0, 410, 0],
            ],
            // [name, share of orders, pending, fulfillment hours, out of stock, damaged weight]
            suppliers: [
                ["Orchid Home Supplies", 0.31, 52, 14, 2, 0.2],
                ["Ceylon Gadget House", 0.26, 44, 19, 3, 0.25],
                ["Bright Living Imports", 0.19, 41, 31, 6, 0.3],
                ["Green Leaf Wellness", 0.15, 26, 11, 0, 0.1],
                ["Little Steps Kids", 0.09, 30, 46, 3, 0.15],
            ],
            // [company, share now, share before, value factor, return weight, fines]
            resellers: [
                ["Lotus Lane Store", 0.162, 0.139, 1.06, 0.7, 4500],
                ["Harbour Trends", 0.131, 0.13, 1.02, 0.95, 8250],
                ["Cinnamon Cart", 0.108, 0.086, 0.97, 0.6, 1500],
                ["Hilltop Deals", 0.094, 0.121, 1.04, 1.5, 16750],
                ["Pearl & Palm", 0.073, 0.071, 0.93, 0.9, 3000],
                ["Daily Basket Co.", 0.051, 0.069, 0.99, 1.8, 12250],
                ["Moonstone Mart", 0, 0.018, 1, 0, 6750],
                ["Sunbeam Retail", 0, 0, 1, 0, 0],
            ],
            stockCards: [9, 6, 5],
            // [product, supplier, units sold in 30 days, available, orders waiting]
            products: [
                ["Portable Blender / White", "Bright Living Imports", 312, 0, 4],
                ["LED Desk Lamp / Black", "Bright Living Imports", 188, 0, 2],
                ["Wireless Earbuds / Navy", "Ceylon Gadget House", 264, 0, 3],
                ["Kids Rain Boots / Size 28", "Little Steps Kids", 97, 0, 3],
                ["Storage Basket Set / Grey", "Orchid Home Supplies", 143, 0, 2],
                ["Phone Stand / Silver", "Ceylon Gadget House", 405, 18, 0],
                ["Herbal Hair Oil / 200 ml", "Green Leaf Wellness", 366, 24, 0],
                ["Kitchen Scale / White", "Orchid Home Supplies", 221, 15, 0],
            ],
            unreconciled: 2,
            failedNotifications: 5,
        },
        my: {
            name: "Malaysia",
            currency: "MYR",
            seed: 47,
            ordersPerDay: 38,
            averageValue: 92,
            resellerCount: 19,
            actions: {
                bankTransfers: [2, "Oldest waiting 1 day", "medium"],
                courierImports: [1, "Uploaded today", "medium"],
                unpaidInvoices: [5, "3 supplier, 2 reseller", "medium"],
                noShipment: [3, "Oldest confirmed 2 days ago", "high"],
                failedBookings: [1, "No shipment created yet", "medium"],
                courierTickets: [2, "None reopened", "low"],
                approvals: [6, "Accounts and products waiting for a decision", "low"],
            },
            approvals: { approvalResellers: 2, approvalSuppliers: 1, approvalProducts: 3 },
            money: {
                supplierInvoiced: 9840,
                supplierPending: 15620,
                resellerInvoiced: 4310,
                resellerPending: 7950,
                bonus: 1240,
                fines: 560,
                noPaymentOrders: 14,
                noPaymentValue: 1288,
            },
            earnings: { service: 2.5, commission: 4.6, courier: 0.7, transfer: 0.1, bonus: 0.9, expenses: 2.1 },
            pipeline: {
                pending: [16, 6, 3],
                first: [5, 3, 1],
                second: [2, 2, 1],
                third: [1, 1, 1],
                hold: [1, 1, 2],
                confirmed: [13, 6, 4],
                outOfStock: [1, 1, 2],
                print: [8, 2, 1],
                printed: [5, 1, 1],
                packing: [7, 2, 0],
                dispatched: [31, 33, 38],
            },
            couriers: [
                ["Rimba Parcel", 0.56, 0.9, 7.8, 1],
                ["Straits Rider", 0.437, 1.13, 7.2, 1],
                ["Kopi Post", 0.003, 1.0, 8.1, 0],
            ],
            suppliers: [
                ["Melur Beauty Supply", 0.42, 18, 16, 1, 0.3],
                ["Kampung Kitchenware", 0.34, 17, 24, 2, 0.45],
                ["Bayu Active Wear", 0.24, 15, 37, 1, 0.25],
            ],
            resellers: [
                ["Seri Corner Shop", 0.21, 0.18, 1.05, 0.8, 60],
                ["Island Pick", 0.17, 0.174, 1.01, 1.0, 95],
                ["Mango Street Online", 0.14, 0.17, 0.96, 1.5, 180],
                ["Teratai Boutique", 0.11, 0.085, 1.03, 0.7, 25],
                ["Weekend Bazaar", 0, 0.03, 1, 0, 80],
                ["Urban Kancil", 0, 0, 1, 0, 0],
            ],
            stockCards: [3, 3, 2],
            products: [
                ["Rice Dispenser / 10 kg", "Kampung Kitchenware", 74, 0, 2],
                ["Matte Lip Set / Rose", "Melur Beauty Supply", 118, 0, 1],
                ["Running Tee / M", "Bayu Active Wear", 53, 0, 1],
                ["Clay Mask / 100 ml", "Melur Beauty Supply", 96, 7, 0],
                ["Steel Lunch Box / Blue", "Kampung Kitchenware", 88, 9, 0],
            ],
            unreconciled: 1,
            failedNotifications: 1,
        },
    };

    // Labels match OrderStatus. Out of Stock is a supplier state of Confirmed orders.
    const PHASES = [
        {
            title: "Call centre",
            stages: [["pending", "Pending"], ["first", "1st Attempt"], ["second", "2nd Attempt"], ["third", "3rd Attempt"], ["hold", "Hold"]],
        },
        {
            title: "Supplier fulfillment",
            stages: [["confirmed", "Confirmed"], ["outOfStock", "Out of Stock"], ["print", "Print"], ["printed", "Printed"], ["packing", "Packing"]],
        },
        { title: "With courier", stages: [["dispatched", "Dispatched"]] },
    ];

    /* ------------------------------------------------------------------ */
    /* Dates are whole-day numbers in UTC, so daylight saving never matters */
    /* ------------------------------------------------------------------ */

    const now = new Date();
    const TODAY = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) / DAY_MS;

    function dateOf(day) {
        return new Date(day * DAY_MS);
    }

    function formatDay(day, options) {
        return dateOf(day).toLocaleDateString("en-GB", Object.assign({ timeZone: "UTC" }, options));
    }

    function longDay(day) {
        return formatDay(day, { day: "numeric", month: "short", year: "numeric" });
    }

    function shortDay(day) {
        return formatDay(day, { day: "numeric", month: "short" });
    }

    function isoDay(day) {
        return dateOf(day).toISOString().slice(0, 10);
    }

    function dayFromIso(value) {
        const time = Date.parse(value + "T00:00:00Z");

        return Number.isNaN(time) ? null : time / DAY_MS;
    }

    function rangeText(range) {
        return range.from === range.to ? longDay(range.from) : longDay(range.from) + " – " + longDay(range.to);
    }

    /* ------------------------------------------------------------------ */
    /* Demo figures: the same day always produces the same numbers        */
    /* ------------------------------------------------------------------ */

    function noise(seed, day, salt) {
        const value = Math.sin(seed * 127.1 + day * 311.7 + salt * 74.7) * 43758.5453;

        return value - Math.floor(value);
    }

    function dayFigures(market, day) {
        const weekday = dateOf(day).getUTCDay();
        const weekFactor = weekday === 0 ? 0.66 : weekday === 6 ? 0.88 : 1.09;
        const growth = Math.max(0.4, 1 - (TODAY - day) * 0.0007);
        const wave = (salt) => noise(market.seed, day, salt);
        const created = Math.round(market.ordersPerDay * growth * weekFactor * (0.9 + 0.2 * wave(1)));
        const delivered = Math.round(created * (0.72 + 0.07 * wave(2)));
        const value = delivered * market.averageValue * (0.95 + 0.1 * wave(5));

        return {
            created: created,
            delivered: delivered,
            returned: Math.round(created * (0.085 + 0.04 * wave(3))),
            cancelled: Math.round(created * (0.06 + 0.03 * wave(4))),
            value: value,
            cash: value * (0.92 + 0.05 * wave(6)),
        };
    }

    function sumDays(market, range) {
        const total = { created: 0, delivered: 0, returned: 0, cancelled: 0, value: 0, cash: 0 };
        for (let day = range.from; day <= range.to; day += 1) {
            const figures = dayFigures(market, day);
            Object.keys(total).forEach((key) => {
                total[key] += figures[key];
            });
        }

        const closed = total.delivered + total.returned;
        total.successRate = closed === 0 ? 0 : (total.delivered / closed) * 100;
        total.activeResellers = Math.round(
            market.resellerCount * 0.8 * (1 - Math.exp(-Math.sqrt(total.created / market.resellerCount) / 2.2)),
        );

        return total;
    }

    /** Splits a whole number by weight so that the parts always add up to it. */
    function split(total, weights) {
        const sum = weights.reduce((carry, weight) => carry + weight, 0);
        if (sum === 0) {
            return weights.map(() => 0);
        }

        const exact = weights.map((weight) => (total * weight) / sum);
        const parts = exact.map(Math.floor);
        let left = total - parts.reduce((carry, part) => carry + part, 0);
        exact
            .map((value, index) => ({ index: index, rest: value - parts[index] }))
            .sort((a, b) => b.rest - a.rest)
            .forEach((item) => {
                if (left > 0) {
                    parts[item.index] += 1;
                    left -= 1;
                }
            });

        return parts;
    }

    /* ------------------------------------------------------------------ */
    /* Formatting                                                         */
    /* ------------------------------------------------------------------ */

    function number(value) {
        return Math.round(value).toLocaleString("en-US");
    }

    function money(market, value) {
        return market.currency + " " + number(value);
    }

    function decimal(value) {
        return value.toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function percentChange(current, previous) {
        return previous === 0 ? null : ((current - previous) / previous) * 100;
    }

    /** tone: "up" means an increase is good, "down" means an increase is bad. */
    function changeHtml(change, unit, tone) {
        if (change === null) {
            return '<span class="text-body">No earlier data</span>';
        }

        const rounded = Math.round(change * 10) / 10;
        if (rounded === 0) {
            return '<span class="text-body">No change</span>';
        }

        const good = tone === "up" ? rounded > 0 : rounded < 0;
        const icon = rounded > 0 ? "ri-arrow-up-line" : "ri-arrow-down-line";
        const sign = rounded > 0 ? "+" : "−";

        return (
            '<span class="' + (good ? "dbt-up" : "dbt-down") + '"><i class="' + icon + '" aria-hidden="true"></i> ' +
            sign + Math.abs(rounded).toFixed(1) + unit + "</span>"
        );
    }

    function badge(text, tone) {
        return '<span class="dbt-badge' + (tone ? " dbt-badge-" + tone : "") + '">' + text + "</span>";
    }

    function slots(name) {
        return page.querySelectorAll('[data-dbt="' + name + '"]');
    }

    function setText(name, text) {
        slots(name).forEach((element) => {
            element.textContent = text;
        });
    }

    // Only constants from this file are written as HTML, never user input.
    function setHtml(name, html) {
        slots(name).forEach((element) => {
            element.innerHTML = html;
        });
    }

    function line(label, value, isTotal) {
        return "<div" + (isTotal ? ' class="dbt-line-total"' : "") + "><dt>" + label + "</dt><dd>" + value + "</dd></div>";
    }

    /* ------------------------------------------------------------------ */
    /* Filters                                                            */
    /* ------------------------------------------------------------------ */

    const marketSelect = document.getElementById("dbtMarket");
    const rangeSelect = document.getElementById("dbtRange");
    const customBox = document.getElementById("dbtCustomRange");
    const fromInput = document.getElementById("dbtFrom");
    const toInput = document.getElementById("dbtTo");
    const rangeError = document.getElementById("dbtRangeError");
    const EARLIEST = TODAY - 364;

    const state = {
        market: MARKETS.lk,
        range: { from: TODAY - 29, to: TODAY },
        rangeLabel: "Last 30 Days",
        grain: "daily",
        resellers: "all",
    };

    function customRange() {
        const from = dayFromIso(fromInput.value);
        const to = dayFromIso(toInput.value);

        if (from === null || to === null) {
            return { error: "Choose both a start date and an end date." };
        }
        if (from > to) {
            return { error: "The start date must be on or before the end date." };
        }
        if (from < EARLIEST || to > TODAY) {
            return { error: "Choose dates between " + longDay(EARLIEST) + " and " + longDay(TODAY) + "." };
        }

        return { from: from, to: to };
    }

    function selectedRange() {
        switch (rangeSelect.value) {
            case "today":
                return { from: TODAY, to: TODAY };
            case "7":
                return { from: TODAY - 6, to: TODAY };
            case "month":
                return { from: TODAY - (dateOf(TODAY).getUTCDate() - 1), to: TODAY };
            case "custom":
                return customRange();
            default:
                return { from: TODAY - 29, to: TODAY };
        }
    }

    function applyRange() {
        customBox.hidden = rangeSelect.value !== "custom";
        const range = selectedRange();
        const message = range.error || "";
        rangeError.textContent = message;
        rangeError.hidden = message === "";

        // An invalid custom range keeps the last valid figures on screen.
        if (message !== "") {
            return;
        }

        state.range = range;
        state.rangeLabel = rangeSelect.options[rangeSelect.selectedIndex].text;
        renderPeriod();
    }

    /* ------------------------------------------------------------------ */
    /* Sections that show the current position                            */
    /* ------------------------------------------------------------------ */

    const SEVERITY = { high: ["High", "danger"], medium: ["Medium", "warning"], low: ["Low", ""] };

    function renderActions(market) {
        Object.keys(market.actions).forEach((key) => {
            const card = page.querySelector('[data-dbt-action="' + key + '"]');
            const [count, note, level] = market.actions[key];
            const [label, tone] = SEVERITY[level];
            card.querySelector("[data-dbt-count]").textContent = number(count);
            card.querySelector("[data-dbt-note]").textContent = note;
            const severity = card.querySelector("[data-dbt-severity]");
            severity.textContent = label;
            severity.className = "dbt-badge" + (tone ? " dbt-badge-" + tone : "");
        });
        Object.keys(market.approvals).forEach((key) => setText(key, number(market.approvals[key])));
    }

    function renderMoney() {
        const html = Object.keys(MARKETS).map((code) => {
            const market = MARKETS[code];
            const figures = market.money;
            const selected = market === state.market;
            const supplier = figures.supplierInvoiced + figures.supplierPending;
            const reseller = figures.resellerInvoiced + figures.resellerPending;

            return (
                '<div class="dbt-currency' + (selected ? " is-selected" : "") + '">' +
                '<div class="d-flex justify-content-between align-items-center gap-2">' +
                '<h4 class="fs-16 fw-medium mb-0">' + market.currency + " · " + market.name + "</h4>" +
                (selected ? '<span class="dbt-tag">Selected</span>' : "") + "</div>" +
                '<p class="dbt-group-title">Owed to suppliers</p><dl class="dbt-lines">' +
                line("Invoiced, unpaid", number(figures.supplierInvoiced)) +
                line("Not yet invoiced", number(figures.supplierPending)) +
                line("Total owed to suppliers", number(supplier), true) + "</dl>" +
                '<p class="dbt-group-title">Owed to resellers</p><dl class="dbt-lines">' +
                line("Invoiced, unpaid", number(figures.resellerInvoiced)) +
                line("Not yet invoiced", number(figures.resellerPending)) +
                line("Total owed to resellers", number(reseller), true) + "</dl>" +
                '<p class="dbt-group-title">Other</p><dl class="dbt-lines">' +
                line("Introducer bonuses payable", number(figures.bonus)) +
                line("Reseller fines owed to Feeder", number(figures.fines)) +
                line(
                    "Delivered, no courier payment recorded (" + number(figures.noPaymentOrders) + " orders)",
                    number(figures.noPaymentValue),
                ) + "</dl></div>"
            );
        });

        setHtml("money", html.join(""));
    }

    function sum(values) {
        return values.reduce((carry, value) => carry + value, 0);
    }

    function ageBar(ages, large) {
        const total = sum(ages);
        const parts = ages.map((count) => '<span style="width:' + (count / total) * 100 + '%"></span>').join("");

        return '<div class="dbt-bar' + (large ? " dbt-bar-lg" : "") + '" aria-hidden="true">' + parts + "</div>";
    }

    function renderPipeline(market) {
        const totals = [0, 0, 0];
        const html = PHASES.map((phase) => {
            let phaseCount = 0;
            const stages = phase.stages.map(([key, label]) => {
                const ages = market.pipeline[key];
                const count = sum(ages);
                const isPart = key === "outOfStock";
                if (!isPart) {
                    phaseCount += count;
                    ages.forEach((value, index) => {
                        totals[index] += value;
                    });
                }

                return (
                    '<div class="dbt-stage' + (isPart ? " dbt-stage-sub" : "") + '">' +
                    '<div class="dbt-stage-row"><span>' + label + "</span><strong>" + number(count) + "</strong></div>" +
                    ageBar(ages, false) +
                    '<div class="d-flex justify-content-between flex-wrap gap-1 fs-13 text-body"><span>' +
                    money(market, count * market.averageValue) + "</span><span>" +
                    number(ages[2]) + " over 48 hours</span></div>" +
                    (isPart ? '<div class="fs-13 text-body">Already counted in Confirmed</div>' : "") +
                    "</div>"
                );
            });

            return (
                '<div class="dbt-phase"><div class="d-flex justify-content-between align-items-baseline gap-2 mb-2">' +
                '<h4 class="fs-16 fw-medium mb-0">' + phase.title + "</h4>" +
                '<span class="fs-14 text-body">' + number(phaseCount) + " orders</span></div>" + stages.join("") + "</div>"
            );
        });
        setHtml("pipeline", html.join(""));

        const open = sum(totals);
        const percents = split(100, totals);
        const legend = AGE_LABELS.map(
            (label, index) =>
                '<li><i style="background:var(--dbt-age-' + (index + 1) + ')" aria-hidden="true"></i>' + label + ": <strong>" +
                number(totals[index]) + "</strong> (" + percents[index] + "%)</li>",
        );
        setHtml(
            "ageing",
            '<p class="fs-14 text-body mb-0">' + number(open) + " open orders worth about " +
                money(market, open * market.averageValue) + "</p>" + ageBar(totals, true) +
                '<ul class="dbt-legend">' + legend.join("") + "</ul>",
        );
    }

    function renderStock(market) {
        const cards = [
            ["Out-of-stock products", "Based on available stock of zero"],
            ["Out-of-stock variants with waiting orders", "Customers are already waiting"],
            ["High demand, low stock", "Example only, no approved limit"],
        ];
        setHtml(
            "stock-cards",
            cards.map(([label, note], index) =>
                '<div class="dbt-tile"><strong>' + number(market.stockCards[index]) + '</strong><span class="d-block fs-14 text-secondary">' +
                label + '</span><span class="fs-13 text-body">' + note + "</span></div>").join(""),
        );
        setHtml(
            "stock",
            market.products.map(([product, supplier, sold, available, waiting]) =>
                '<tr><th scope="row">' + product + "</th><td>" + supplier + '</td><td class="text-end">' + number(sold) +
                '</td><td class="text-end">' + number(available) + '</td><td class="text-end">' + number(waiting) + "</td><td>" +
                (available === 0 ? badge("Out of stock", "danger") : badge("Low stock example", "warning")) + "</td></tr>").join(""),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Sections that follow the date range                                */
    /* ------------------------------------------------------------------ */

    function renderKpis(market, current, previous) {
        const kpis = {
            created: [number(current.created), "up"],
            delivered: [number(current.delivered), "up"],
            returned: [number(current.returned), "down"],
            successRate: [current.successRate.toFixed(1) + "%", "up"],
            value: [money(market, current.value), "up"],
            cash: [money(market, current.cash), "up"],
            activeResellers: [number(current.activeResellers), "up"],
        };

        Object.keys(kpis).forEach((key) => {
            const card = page.querySelector('[data-dbt-kpi="' + key + '"]');
            const [text, tone] = kpis[key];
            const change = key === "successRate"
                ? changeHtml(current[key] - previous[key], " points", tone)
                : changeHtml(percentChange(current[key], previous[key]), "%", tone);
            card.querySelector("[data-dbt-value]").textContent = text;
            card.querySelector("[data-dbt-delta]").innerHTML = change + ' <span class="text-body">vs previous period</span>';
        });
        page.querySelector('[data-dbt-kpi="activeResellers"] [data-dbt-kpi-note]').textContent =
            "of " + market.resellerCount + " approved resellers";
    }

    function renderEarnings(market, excluded, delivered) {
        const rates = market.earnings;
        const counted = delivered - excluded;
        const amount = (rate) => Math.round(rate * counted);
        const income = [amount(rates.service), amount(rates.commission), amount(rates.courier), amount(rates.transfer)];

        setHtml(
            "earnings",
            '<dl class="dbt-lines">' +
                line("Service Charges", money(market, income[0])) +
                line("Company Commission", money(market, income[1])) +
                line("Courier Charge Difference", money(market, income[2])) +
                line("Transfer Fees", money(market, income[3])) + "</dl>" +
                '<div class="dbt-total"><span>Estimated Feeder Earnings — Demo</span><strong>' + money(market, sum(income)) +
                "</strong></div>" +
                '<p class="dbt-group-title">Costs shown separately, not deducted above</p><dl class="dbt-lines">' +
                line("Bonuses", money(market, amount(rates.bonus))) +
                line("Company Expenses", money(market, amount(rates.expenses))) + "</dl>" +
                '<p class="dbt-group-title">Coverage</p><dl class="dbt-lines">' +
                line("Orders Excluded from Earnings Calculation", number(excluded) + " of " + number(delivered)) + "</dl>",
        );
    }

    function renderClosed(current) {
        const tiles = [["Delivered", current.delivered], ["Returned", current.returned], ["Cancelled", current.cancelled]];
        setHtml(
            "closed",
            tiles.map(([label, count]) =>
                '<div class="dbt-tile"><strong>' + number(count) + '</strong><span class="fs-14 text-body">' + label + "</span></div>").join(""),
        );
    }

    function renderCouriers(market, current) {
        const delivered = split(current.delivered, market.couriers.map((row) => row[1]));
        const returned = split(current.returned, market.couriers.map((row) => row[1] * row[2]));

        setHtml(
            "couriers",
            market.couriers.map(([name, , , charge, tickets], index) => {
                const evaluated = delivered[index] + returned[index];
                const rate = evaluated === 0 ? null : (delivered[index] / evaluated) * 100;
                const rateHtml = rate === null
                    ? '<span class="text-body">No orders</span>'
                    : '<div class="dbt-rate"><span>' + rate.toFixed(1) + '%</span><div class="dbt-rate-track" aria-hidden="true"><span style="width:' +
                      rate + '%"></span></div>' + (evaluated < LOW_SAMPLE ? badge("Low sample", "") : "") + "</div>";

                return (
                    '<tr><th scope="row">' + name + '</th><td class="text-end">' + number(evaluated) + '</td><td class="text-end">' +
                    number(delivered[index]) + '</td><td class="text-end">' + number(returned[index]) + "</td><td>" + rateHtml +
                    '</td><td class="text-end">' + market.currency + " " + decimal(charge) + '</td><td class="text-end">' +
                    number(tickets) + "</td></tr>"
                );
            }).join(""),
        );
    }

    function renderSuppliers(market, current) {
        const volume = split(current.created, market.suppliers.map((row) => row[1]));
        const damaged = split(Math.round(current.returned * 0.07), market.suppliers.map((row) => row[5]));

        setHtml(
            "suppliers",
            market.suppliers.map(([name, , pending, hours, outOfStock], index) =>
                '<tr><th scope="row">' + name + '</th><td class="text-end">' + number(volume[index]) + '</td><td class="text-end">' +
                number(pending) + '</td><td class="text-end">' + hours + ' hours</td><td class="text-end">' + number(outOfStock) +
                '</td><td class="text-end">' + number(damaged[index]) + "</td></tr>").join(""),
        );
    }

    function renderResellers(market, current, previous) {
        // The last part is every reseller that is not in the sample list.
        const parts = (total, weights) => split(total, weights.concat(Math.max(0, 1 - sum(weights))));
        const delivered = parts(current.delivered, market.resellers.map((row) => row[1]));
        const before = parts(previous.delivered, market.resellers.map((row) => row[2]));
        const returned = parts(current.returned, market.resellers.map((row) => row[1] * row[4]));

        const rows = market.resellers.map(([name, , , factor, , fines], index) => {
            const orders = delivered[index];
            const change = percentChange(orders, before[index]);
            const closed = orders + returned[index];
            let status = ["Steady", ""];
            if (orders === 0) {
                status = ["No sales", "danger"];
            } else if (change !== null && change > 5) {
                status = ["Growing", "success"];
            } else if (change !== null && change < -5) {
                status = ["Declining", "warning"];
            }

            return {
                attention: orders === 0 || status[0] === "Declining",
                html:
                    '<tr><th scope="row">' + name.replace("&", "&amp;") + '</th><td class="text-end">' +
                    number(orders * market.averageValue * factor) + '</td><td class="text-end">' + number(orders) +
                    '</td><td class="text-end">' + changeHtml(change, "%", "up") + '</td><td class="text-end">' +
                    (closed === 0 ? "—" : ((returned[index] / closed) * 100).toFixed(1) + "%") + '</td><td class="text-end">' +
                    number(fines) + "</td><td>" + badge(status[0], status[1]) + "</td></tr>",
            };
        }).filter((row) => state.resellers === "all" || row.attention);

        setHtml(
            "resellers",
            rows.length > 0
                ? rows.map((row) => row.html).join("")
                : '<tr><td colspan="7" class="text-body">No sample resellers match this view.</td></tr>',
        );
    }

    function healthItem(label, value, tone) {
        return "<li><span>" + label + "</span>" + badge(value, tone) + "</li>";
    }

    function renderHealth(market, excluded) {
        setHtml(
            "quality",
            healthItem("Delivered orders missing earnings records", number(excluded) + " in period", "warning") +
                healthItem("Delivered orders missing courier charges", number(Math.round(excluded * 0.6)) + " in period", "warning") +
                healthItem("Unreconciled courier imports", number(market.unreconciled), "warning"),
        );
        setHtml(
            "system",
            healthItem("Failed notifications", number(market.failedNotifications), "warning") +
                healthItem("Last automatic settlement batch", "Yesterday, 23:30 (demo)", "") +
                healthItem("File storage", "Not monitored yet", "") +
                healthItem("Courier and Sellora integrations", "Not monitored yet", ""),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Trend charts                                                       */
    /* ------------------------------------------------------------------ */

    function trendBuckets(grain) {
        const buckets = [];
        if (grain === "daily") {
            for (let day = TODAY - 29; day <= TODAY; day += 1) {
                buckets.push({ label: shortDay(day), from: day, to: day });
            }
        } else if (grain === "weekly") {
            for (let index = 11; index >= 0; index -= 1) {
                const to = TODAY - index * 7;
                buckets.push({ label: shortDay(to - 6) + " – " + shortDay(to), from: to - 6, to: to });
            }
        } else {
            const today = dateOf(TODAY);
            for (let index = 11; index >= 0; index -= 1) {
                const from = Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - index, 1) / DAY_MS;
                const next = Date.UTC(today.getUTCFullYear(), today.getUTCMonth() - index + 1, 1) / DAY_MS;
                buckets.push({
                    label: formatDay(from, { month: "short", year: "2-digit" }) + (index === 0 ? " (so far)" : ""),
                    from: from,
                    to: Math.min(next - 1, TODAY),
                });
            }
        }

        return buckets;
    }

    const TREND_WINDOW = { daily: "Last 30 days", weekly: "Last 12 weeks", monthly: "Last 12 months" };

    function chartBase(labels, dark) {
        const lineColor = dark ? "#3a4250" : "#e0e0e0";
        const textColor = dark ? "#c5cdd6" : "#566373";

        return {
            chart: {
                height: 320,
                fontFamily: "Outfit",
                foreColor: textColor,
                toolbar: { show: false },
                zoom: { enabled: false },
                animations: { enabled: false },
            },
            dataLabels: { enabled: false },
            grid: { borderColor: lineColor, strokeDashArray: 5 },
            legend: { position: "top", fontSize: "14px", labels: { colors: textColor }, itemMargin: { horizontal: 10 } },
            noData: { text: "No demo data for this view", style: { color: textColor, fontSize: "14px" } },
            tooltip: { theme: dark ? "dark" : "light" },
            xaxis: {
                categories: labels,
                tickPlacement: "on",
                axisBorder: { color: lineColor },
                axisTicks: { color: lineColor },
                labels: { rotate: -45, hideOverlappingLabels: true, style: { fontSize: "12px" } },
                tooltip: { enabled: false },
            },
        };
    }

    function chartOptions() {
        const dark = document.body.getAttribute("data-theme") === "dark";
        const market = state.market;
        const buckets = trendBuckets(state.grain);
        const totals = buckets.map((bucket) => sumDays(market, bucket));
        const labels = buckets.map((bucket) => bucket.label);
        const pick = (key) => totals.map((total) => Math.round(total[key]));
        const orders = chartBase(labels, dark);
        const value = chartBase(labels, dark);

        orders.chart.type = "line";
        orders.series = [
            { name: "Created", data: pick("created") },
            { name: "Delivered", data: pick("delivered") },
            { name: "Returned", data: pick("returned") },
            { name: "Cancelled", data: pick("cancelled") },
        ];
        orders.colors = ["#4f7fd9", "#1f9d61", "#ef4923", "#8b96a8"];
        orders.stroke = { curve: "straight", width: 2, dashArray: [0, 0, 0, 5] };
        orders.xaxis.tickAmount = state.grain === "daily" ? 10 : undefined;
        orders.yaxis = { min: 0, forceNiceScale: true, labels: { formatter: number } };
        orders.tooltip.shared = true;
        orders.tooltip.intersect = false;

        value.chart.type = "bar";
        value.series = [{ name: "Delivered order value", data: pick("value") }];
        value.colors = ["#ef4923"];
        value.plotOptions = { bar: { columnWidth: "60%", borderRadius: 2 } };
        value.legend.show = false;
        value.xaxis.tickAmount = state.grain === "daily" ? 6 : undefined;
        value.yaxis = {
            min: 0,
            labels: {
                formatter: (amount) =>
                    Number(amount || 0).toLocaleString("en-US", { notation: "compact", maximumFractionDigits: 1 }),
            },
        };
        value.tooltip.y = { formatter: (amount) => money(market, amount) };

        return { orders: orders, value: value };
    }

    let charts = null;

    function renderTrends() {
        setText("trend-window", TREND_WINDOW[state.grain]);
        const options = chartOptions();

        if (charts === null) {
            charts = {
                orders: new ApexCharts(document.getElementById("dbtOrdersChart"), options.orders),
                value: new ApexCharts(document.getElementById("dbtValueChart"), options.value),
            };
            charts.orders.render();
            charts.value.render();

            return;
        }

        charts.orders.updateOptions(options.orders, false, false);
        charts.value.updateOptions(options.value, false, false);
    }

    /* ------------------------------------------------------------------ */
    /* Rendering and events                                               */
    /* ------------------------------------------------------------------ */

    function renderPeriod() {
        const market = state.market;
        const length = state.range.to - state.range.from + 1;
        const previousRange = { from: state.range.from - length, to: state.range.from - 1 };
        const current = sumDays(market, state.range);
        const previous = sumDays(market, previousRange);
        const excluded = Math.round(current.delivered * 0.016);

        setText("period-label", state.rangeLabel);
        setText("period-dates", market.name + ", " + rangeText(state.range));
        setText("previous-dates", rangeText(previousRange));
        renderKpis(market, current, previous);
        renderEarnings(market, excluded, current.delivered);
        renderClosed(current);
        renderCouriers(market, current);
        renderSuppliers(market, current);
        renderResellers(market, current, previous);
        renderHealth(market, excluded);
    }

    function renderMarket() {
        setText("currency", state.market.currency);
        renderActions(state.market);
        renderMoney();
        renderPipeline(state.market);
        renderStock(state.market);
        renderPeriod();
        renderTrends();
    }

    function bindSegment(attribute, onChange) {
        const buttons = page.querySelectorAll("[" + attribute + "]");
        buttons.forEach((button) => {
            button.addEventListener("click", () => {
                buttons.forEach((other) => other.setAttribute("aria-pressed", String(other === button)));
                onChange(button.getAttribute(attribute));
            });
        });
    }

    fromInput.min = isoDay(EARLIEST);
    fromInput.max = isoDay(TODAY);
    toInput.min = isoDay(EARLIEST);
    toInput.max = isoDay(TODAY);
    fromInput.value = isoDay(TODAY - 13);
    toInput.value = isoDay(TODAY);

    marketSelect.addEventListener("change", () => {
        state.market = MARKETS[marketSelect.value];
        renderMarket();
    });
    rangeSelect.addEventListener("change", applyRange);
    fromInput.addEventListener("change", applyRange);
    toInput.addEventListener("change", applyRange);
    bindSegment("data-dbt-grain", (grain) => {
        state.grain = grain;
        renderTrends();
    });
    bindSegment("data-dbt-resellers", (view) => {
        state.resellers = view;
        renderPeriod();
    });
    new MutationObserver(renderTrends).observe(document.body, { attributes: true, attributeFilter: ["data-theme"] });

    renderMarket();
})();
