(() => {
    'use strict';

    const key = 'portafoglio.theme';
    const root = document.documentElement;
    // Prima del foglio di stile, per evitare un lampo chiaro tra due pagine.
    try {
        if (localStorage.getItem(key) === 'dark') root.dataset.theme = 'dark';
    } catch {
        // Il tema resta utilizzabile anche con la memoria del browser bloccata.
    }

    // I canvas non ereditano i colori CSS. Mantieni le opzioni originali per
    // il ritorno al tema chiaro e per la stampa, senza ricreare i grafici.
    function brighten(color) {
        if (Array.isArray(color)) return color.map(brighten);
        if (typeof color !== 'string') return color;
        return Chart.helpers.color(color).mix(Chart.helpers.color('#fff'), 0.6).saturate(0.35).hexString();
    }

    function chartTheme(chart) {
        const labels = chart.options.plugins.legend.labels.color;
        const axes = Object.entries(chart.options.scales).map(([id, axis]) => ({
            id, ticks: axis.ticks.color, grid: axis.grid.color, title: axis.title.color
        }));
        const series = chart.data.datasets.map(({ borderColor, backgroundColor }) => ({
            borderColor, backgroundColor
        }));

        return (dark, text, grid) => {
            chart.options.plugins.legend.labels.color = dark ? text : labels;
            for (const axis of axes) {
                const scale = chart.options.scales[axis.id];
                scale.ticks.color = dark ? text : axis.ticks;
                scale.title.color = dark ? text : axis.title;
                scale.grid.color = dark ? grid : axis.grid;
            }
            chart.data.datasets.forEach((dataset, i) => {
                const { borderColor, backgroundColor } = series[i];
                dataset.borderColor = dark ? brighten(borderColor) : borderColor;
                if (Array.isArray(backgroundColor) || backgroundColor === borderColor) {
                    dataset.backgroundColor = dark ? brighten(backgroundColor) : backgroundColor;
                }
            });
            chart.update('none');
        };
    }

    document.addEventListener('DOMContentLoaded', () => {
        const toggle = document.querySelector('.theme-toggle');
        const charts = Object.values(window.Chart?.instances ?? {}).map(chartTheme);
        let chartsDark = false;
        const updateCharts = dark => {
            if (!charts.length || chartsDark === dark) return;
            const style = getComputedStyle(root);
            const text = style.getPropertyValue('--text').trim();
            const grid = style.getPropertyValue('--line').trim();
            for (const update of charts) update(dark, text, grid);
            chartsDark = dark;
        };
        const apply = dark => {
            root.dataset.theme = dark ? 'dark' : 'light';
            toggle.setAttribute('aria-pressed', String(dark));
            toggle.title = dark ? 'Passa al tema chiaro' : 'Passa al tema scuro';
            updateCharts(dark);
        };

        apply(root.dataset.theme === 'dark');
        toggle.hidden = false;
        toggle.addEventListener('click', () => {
            apply(root.dataset.theme !== 'dark');
            try {
                localStorage.setItem(key, root.dataset.theme);
            } catch {
                // In questa pagina la scelta è già attiva.
            }
        });
        window.addEventListener('storage', event => {
            if (event.key === key || event.key === null) apply(event.newValue === 'dark');
        });
        window.addEventListener('beforeprint', () => updateCharts(false));
        window.addEventListener('afterprint', () => updateCharts(root.dataset.theme === 'dark'));
    });
})();
