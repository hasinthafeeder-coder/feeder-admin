(function () {
    "use strict";

    const element = document.getElementById("total_sales_chart");
    if (!element || element.dataset.liveTotalSales !== "1") {
        return;
    }

    const card = document.getElementById("adminTotalSalesCard");
    const toggle = document.getElementById("totalSalesPeriodToggle");
    const status = document.getElementById("totalSalesChartStatus");
    const retry = document.getElementById("totalSalesChartRetry");
    const endpoint = card ? card.dataset.totalSalesUrl || "" : "";
    const labelStyle = { colors: "#919aa3", fontSize: "14px", fontFamily: "Outfit" };

    function isDarkMode() {
        return document.body.getAttribute("data-theme") === "dark";
    }

    function parseChart(raw) {
        const data = typeof raw === "string" ? JSON.parse(raw) : raw;
        if (!data || !Array.isArray(data.labels)) {
            throw new Error("Invalid sales chart data");
        }

        return data;
    }

    function initialChartData() {
        const payload = document.getElementById("adminTotalSalesChartData");
        if (payload && payload.textContent) {
            return parseChart(payload.textContent);
        }

        return parseChart(element.dataset.chart || "{}");
    }

    function salesLabel(data) {
        if (data.mixed_currencies) {
            return "Sales";
        }

        return data.currency_code ? "Sales (" + data.currency_code + ")" : "Sales";
    }

    function seriesFor(data) {
        const salesName = salesLabel(data);

        return [
            { name: "Orders Completed", data: data.completed_orders },
            { name: "Orders Incompleted", data: data.incomplete_orders },
            { name: salesName + " Completed", data: data.completed_sales },
            { name: salesName + " Incompleted", data: data.incomplete_sales },
        ];
    }

    function optionsFor(data) {
        const dark = isDarkMode();
        const salesName = salesLabel(data);

        return {
            series: seriesFor(data),
            chart: {
                height: 282,
                type: "line",
                animations: { speed: 500 },
                toolbar: { show: false },
                foreColor: dark ? "#c5cdd6" : "#919aa3",
            },
            colors: ["#8b96a8", "#8b96a8", "#EF4923", "#EF4923"],
            dataLabels: { enabled: false },
            stroke: {
                curve: "straight",
                width: [2, 2, 2, 2],
                dashArray: [0, 6, 0, 6],
            },
            xaxis: {
                categories: data.labels,
                tickAmount: data.labels.length > 12 ? 8 : undefined,
                axisBorder: { show: false, color: dark ? "#3a4250" : "#e0e0e0" },
                axisTicks: { show: true, color: dark ? "#3a4250" : "#e0e0e0" },
                labels: {
                    style: labelStyle,
                    rotate: data.labels.length > 12 ? -45 : 0,
                    hideOverlappingLabels: true,
                    trim: false,
                },
            },
            yaxis: [
                {
                    seriesName: ["Orders Completed", "Orders Incompleted"],
                    tickAmount: 3,
                    min: 0,
                    forceNiceScale: true,
                    decimalsInFloat: 0,
                    labels: { style: labelStyle },
                    title: { text: "Orders", style: { color: "#919aa3", fontFamily: "Outfit" } },
                },
                {
                    seriesName: [salesName + " Completed", salesName + " Incompleted"],
                    opposite: true,
                    tickAmount: 3,
                    min: 0,
                    labels: {
                        style: labelStyle,
                        formatter: function (value) {
                            return Number(value || 0).toLocaleString(undefined, {
                                maximumFractionDigits: 0,
                            });
                        },
                    },
                    title: { text: salesName, style: { color: dark ? "#ff8466" : "#EF4923", fontFamily: "Outfit" } },
                },
            ],
            legend: {
                position: "top",
                fontSize: "14px",
                fontFamily: "Outfit",
                labels: { colors: dark ? "#c5cdd6" : "#919aa3" },
                itemMargin: { horizontal: 12, vertical: 0 },
            },
            markers: { hover: { sizeOffset: 5 } },
            grid: {
                strokeDashArray: 5,
                borderColor: dark ? "#3a4250" : "#e0e0e0",
            },
            tooltip: {
                theme: dark ? "dark" : "light",
                shared: true,
                intersect: false,
                y: {
                    formatter: function (value, context) {
                        const seriesName = context.w.config.series[context.seriesIndex].name || "";
                        if (seriesName.indexOf("Sales") === 0) {
                            const amount = Number(value || 0).toLocaleString(undefined, {
                                minimumFractionDigits: 2,
                                maximumFractionDigits: 2,
                            });
                            return (data.currency_code ? data.currency_code + " " : "") + amount;
                        }

                        return String(Math.round(Number(value || 0)));
                    },
                },
            },
            noData: { text: "No orders for this period" },
        };
    }

    let chartData;
    try {
        chartData = initialChartData();
    } catch (error) {
        console.error("Unable to read sales chart", error);
        chartData = {
            period: "all_time",
            period_label: "All Time",
            labels: [],
            completed_orders: [],
            incomplete_orders: [],
            completed_sales: [],
            incomplete_sales: [],
            currency_code: null,
            mixed_currencies: false,
            sales_available: true,
            has_data: false,
        };
    }
    const chart = new ApexCharts(element, optionsFor(chartData));
    let lastApplied = chartData.period || "all_time";
    let inFlight = null;
    let requestId = 0;
    let controller = null;
    let hasError = false;
    let rendered = false;
    let updateQueue = Promise.resolve(chart.render()).then(
        function () {
            rendered = true;
        },
        function (error) {
            console.error("Unable to render sales chart", error);
            showError();
        },
    );

    function setStatus(message, isError) {
        if (!status) {
            return;
        }

        status.hidden = message === "";
        status.textContent = message;
        status.classList.toggle("text-danger", Boolean(isError));
        status.classList.toggle("text-secondary", !isError);
    }

    function showEmptyState(data) {
        if (data.mixed_currencies) {
            setStatus("Order counts are shown. Sales amounts are omitted because this period contains more than one currency.", false);
            return;
        }

        setStatus(data.has_data ? "" : "No orders for this period.", false);
    }

    function showError() {
        hasError = true;
        setStatus("Unable to load sales. Previous data may be shown.", true);
        if (retry) {
            retry.hidden = false;
        }
        element.style.opacity = "0.35";
        element.setAttribute("aria-busy", "false");
    }

    function applyTheme() {
        if (!rendered) {
            return;
        }

        chart.updateOptions(optionsFor(chartData), false, false);
    }

    showEmptyState(chartData);

    async function refresh(period, force) {
        if (!endpoint) {
            setStatus("Total sales endpoint is not configured.", true);
            return;
        }

        if (!force && (period === inFlight || (inFlight === null && !hasError && period === lastApplied))) {
            return;
        }

        const currentId = ++requestId;
        if (controller) {
            controller.abort();
        }
        controller = new AbortController();
        inFlight = period;
        setStatus("Loading sales...", false);
        if (retry) {
            retry.hidden = true;
        }
        element.style.opacity = "0.35";
        element.setAttribute("aria-busy", "true");

        try {
            const params = new URLSearchParams({ period: period });
            const response = await fetch(endpoint + "?" + params.toString(), {
                headers: { Accept: "application/json" },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error("Sales request failed (" + response.status + ")");
            }

            const next = await response.json();
            if (currentId !== requestId) {
                return;
            }
            if (
                !Array.isArray(next.labels) ||
                !Array.isArray(next.completed_orders) ||
                !Array.isArray(next.incomplete_orders) ||
                !Array.isArray(next.completed_sales) ||
                !Array.isArray(next.incomplete_sales) ||
                next.labels.length !== next.completed_orders.length ||
                next.labels.length !== next.incomplete_orders.length ||
                next.labels.length !== next.completed_sales.length ||
                next.labels.length !== next.incomplete_sales.length
            ) {
                throw new Error("Invalid sales chart data");
            }

            const update = updateQueue.then(async function () {
                if (currentId !== requestId) {
                    return;
                }
                if (!rendered) {
                    await chart.render();
                    rendered = true;
                }
                if (currentId !== requestId) {
                    return;
                }
                chartData = next;
                await chart.updateOptions(optionsFor(next), false, false);
            });
            updateQueue = update.then(
                function () {},
                function () {},
            );
            await update;
            if (currentId !== requestId) {
                return;
            }
            lastApplied = next.period || period;
            hasError = false;
            if (toggle) {
                toggle.textContent = next.period_label || toggle.textContent;
            }
            showEmptyState(next);
            element.style.opacity = "";
            element.setAttribute("aria-busy", "false");
        } catch (error) {
            if (currentId !== requestId || (error && error.name === "AbortError")) {
                return;
            }
            console.error("Unable to update sales chart", error);
            showError();
        } finally {
            if (currentId === requestId) {
                inFlight = null;
                controller = null;
            }
        }
    }

    if (card) {
        card.addEventListener("click", function (event) {
            const button = event.target.closest(".total-sales-period-option");
            if (!button) {
                return;
            }

            refresh(button.dataset.period, false);
        });
    }

    if (retry) {
        retry.addEventListener("click", function () {
            refresh(lastApplied, true);
        });
    }

    const themeObserver = new MutationObserver(applyTheme);
    themeObserver.observe(document.body, { attributes: true, attributeFilter: ["data-theme"] });
})();
