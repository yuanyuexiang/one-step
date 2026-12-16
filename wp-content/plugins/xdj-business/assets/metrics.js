(() => {
    const config = window.xdjMetrics;
    const checkbox = document.querySelector('[data-daily-visitor]');
    if (!config || navigator.doNotTrack === '1' || navigator.globalPrivacyControl) {
        checkbox?.closest('label')?.remove();
        return;
    }
    const {url, ...context} = config;
    const source = document.referrer ? new URL(document.referrer).hostname : '';
    let channel = 'direct';
    if (new URLSearchParams(location.search).has('utm_source')) channel = 'campaign';
    else if (source && source !== location.hostname) {
        channel = /(^|\.)(google|bing|baidu|duckduckgo)\./.test(source) ? 'search' :
            /(^|\.)(instagram|facebook|linkedin|tiktok)\./.test(source) ? 'social' : 'referral';
    }
    const form = document.querySelector('main .inquiry-form');
    if (form && form.elements.channel.value !== 'market') form.elements.channel.value = channel;
    function record(event, value, via) {
        const payload = { ...context, event, value, channel: via || form?.elements.channel.value || channel };
        fetch(url, {method:'POST', credentials:'omit', referrerPolicy:'no-referrer', keepalive:true,
            headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)}).catch(() => {});
    }
    record('view');
    if (checkbox) {
        const key = 'xdj-daily-count';
        function count() {
            const day = new Date().toISOString().slice(0,10);
            if (localStorage.getItem(key) === day) return;
            localStorage.setItem(key, day);
            record('visitor');
        }
        try {
            checkbox.checked = Boolean(localStorage.getItem(key));
            if (checkbox.checked) count();
            checkbox.addEventListener('change', () => {
                if (checkbox.checked) count();
                else localStorage.removeItem(key);
            });
        } catch { checkbox.closest('label').remove(); }
    }
    document.querySelectorAll('.inquiry-form').forEach(current => {
        const origin = current.elements.channel;
        current.addEventListener('input', () => record('start', undefined, origin.value), {once:true});
        current.addEventListener('xdj-saved', () => record('saved', undefined, origin.value));
    });
    document.querySelector('#assistant-form')?.addEventListener('submit', () => record('assistant'));
    document.addEventListener('click', event => {
        if (event.target.closest('a[href^="tel:"]')) record('phone');
        if (event.target.closest('a[href^="mailto:"]')) record('email');
        if (event.target.closest('[data-draft]')) record('draft');
    });
    document.querySelector('.contact-tools details')?.addEventListener('toggle', event => {
        if (event.target.open) record('wechat');
    });
    for (const metric of ['LCP','CLS','INP']) {
        window.webVitals?.['on'+metric]?.(({value}) => record(metric.toLowerCase(), value));
    }
})();
