(function () {
    "use strict";

    const element = document.getElementById("profit_chart");
    const payload = document.getElementById("adminProfitChartData");
    if (!element || element.dataset.liveProfit !== "1" || !payload) {
        return;
    }

    const card = document.getElementById("adminProfitCard");
    const toggle = document.getElementById("profitPeriodToggle");
    const total = document.getElementById("profitTotal");
    const status = document.getElementById("profitChartStatus");
    const retry = document.getElementById("profitChartRetry");
    const labelStyle = { colors: "#919aa3", fontSize: "14px", fontFamily: "Outfit" };

    let chartData = JSON.parse(payload.textContent);
    let requestedPeriod = chartData.period;
    let failed = false;
    let controller = null;

    function money(currency, value) {
        const amount = Number(value || 0).toLocaleString("en-US", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });

        return currency ? currency + " " + amount : amount;
    }

    function seriesFor(data) {
        if (data.series.length === 0) {
            return [{ name: "Profit", data: data.labels.map(() => 0) }];
        }

        return data.series.map((item) => ({
            name: "Profit (" + item.currency_code + ")",
            data: item.profit.map(Number),
        }));
    }

    function optionsFor(data) {
        const dark = document.body.getAttribute("data-theme") === "dark";
        const lineColor = dark ? "#3a4250" : "#e0e0e0";

        return {
            series: seriesFor(data),
            chart: {
                height: 224,
                type: "line",
                zoom: { enabled: false },
                toolbar: { show: false },
            },
            dataLabels: { enabled: false },
            stroke: { curve: "straight" },
            // A single day has no line to draw, so show its point.
            markers: { size: data.labels.length === 1 ? 5 : 0 },
            colors: ["#EF4923", "#8b96a8"],
            legend: {
                show: data.series.length > 1,
                fontFamily: "Outfit",
                labels: { colors: "#919aa3" },
            },
            grid: {
                strokeDashArray: 5,
                borderColor: lineColor,
                row: {
                    colors: [dark ? "#2a3140" : "#f4f6fc", "transparent"],
                    opacity: 0.5,
                },
            },
            xaxis: {
                categories: data.labels,
                axisBorder: { show: false, color: lineColor },
                axisTicks: { show: false, color: lineColor },
                labels: { show: false, style: labelStyle },
                tooltip: { enabled: false },
            },
            yaxis: {
                labels: { show: false, style: labelStyle },
            },
            tooltip: {
                theme: dark ? "dark" : "light",
                y: {
                    formatter: function (value, context) {
                        const item = data.series[context.seriesIndex];

                        return money(item ? item.currency_code : "", value);
                    },
                },
            },
        };
    }

    function setStatus(message, isError) {
        status.hidden = message === "";
        status.textContent = message;
        status.classList.toggle("text-danger", isError);
        status.classList.toggle("text-secondary", !isError);
    }

    function setBusy(busy) {
        element.style.opacity = busy ? "0.35" : "";
        element.setAttribute("aria-busy", busy ? "true" : "false");
    }

    function showDataStatus(data) {
        if (data.omitted_remittances > 0) {
            setStatus(
                data.omitted_remittances +
                    " courier remittance(s) are not included because their amount, currency or date is not recorded.",
                false,
            );
            return;
        }

        setStatus(data.has_data ? "" : "No income or payments recorded for this period.", false);
    }

    function showTotals(data) {
        total.textContent = data.series.map((item) => item.total_label).join(" | ") || "0.00";
    }

    const chart = new ApexCharts(element, optionsFor(chartData));
    const ready = chart.render();
    showDataStatus(chartData);

    async function refresh(period) {
        if (controller) {
            controller.abort();
        }

        const current = new AbortController();
        controller = current;
        requestedPeriod = period;
        retry.hidden = true;
        setStatus("Loading profit...", false);
        setBusy(true);

        try {
            const response = await fetch(card.dataset.profitUrl + "?" + new URLSearchParams({ period: period }), {
                headers: { Accept: "application/json" },
                signal: current.signal,
            });
            if (!response.ok) {
                throw new Error("Profit request failed (" + response.status + ")");
            }

            const next = await response.json();
            if (!Array.isArray(next.labels) || !Array.isArray(next.series)) {
                throw new Error("Invalid profit chart data");
            }

            await ready;
            if (controller !== current) {
                return;
            }

            chartData = next;
            failed = false;
            toggle.textContent = next.period_label;
            showTotals(next);
            showDataStatus(next);
            setBusy(false);
            await chart.updateOptions(optionsFor(next), false, false);
        } catch (error) {
            if (controller !== current) {
                return;
            }

            console.error("Unable to update profit chart", error);
            failed = true;
            setBusy(false);
            setStatus("Unable to load profit. " + chartData.period_label + " is still shown.", true);
            retry.hidden = false;
        }
    }

    card.addEventListener("click", function (event) {
        const button = event.target.closest(".profit-period-option");
        if (button && (failed || button.dataset.period !== requestedPeriod)) {
            refresh(button.dataset.period);
        }
    });

    retry.addEventListener("click", function () {
        refresh(requestedPeriod);
    });

    new MutationObserver(function () {
        ready.then(() => chart.updateOptions(optionsFor(chartData), false, false));
    }).observe(document.body, { attributes: true, attributeFilter: ["data-theme"] });
})();
