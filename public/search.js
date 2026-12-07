'use strict';
const search = document.getElementById('search-query');
const results = document.getElementById('search-results');
if (search && results) {
    let timer, pending, version = 0;
    const csrf = document.querySelector('#search-form input[name="csrf"]').value;
    const hidden = (name, value) => Object.assign(document.createElement('input'), {type:'hidden', name, value});
    const notice = (message) => {
        const p = document.createElement('p');
        p.className = 'notice'; p.textContent = message; results.append(p);
    };
    search.addEventListener('input', () => {
        clearTimeout(timer); pending?.abort(); const current = ++version;
        const q = search.value.trim(); results.replaceChildren();
        if (!q) return;
        timer = setTimeout(async () => {
            pending = new AbortController();
            try {
                const response = await fetch('index.php?api=search&q=' + encodeURIComponent(q), {signal:pending.signal, cache:'no-store'});
                const data = await response.json();
                if (current !== version) return;
                results.replaceChildren();
                if (!response.ok) { notice(data.error || 'Błąd wyszukiwania.'); return; }
                if (!data.results.length) notice('Brak towaru w tym magazynie. Możesz wpisać go ręcznie.');
                if (data.more) notice('Pokazano pierwsze 50 wyników. Doprecyzuj wyszukiwanie.');
                for (const p of data.results) {
                    const form = document.createElement('form'); form.method = 'post'; form.className = 'result';
                    form.append(hidden('csrf',csrf),hidden('action','select'),hidden('kod',p.kod));
                    const text = document.createElement('div');
                    const title = document.createElement('strong'); title.textContent = p.nazwa;
                    text.append(title,document.createElement('br'),document.createTextNode('Kod: '+p.kod+' · EAN: '+(p.ean || 'brak')+' · '+p.jednostka));
                    const button = document.createElement('button'); button.textContent = 'Wybierz';
                    form.append(text,button); results.append(form);
                }
            } catch (e) {
                if (e.name !== 'AbortError' && current === version) notice('Nie udało się pobrać podpowiedzi. Naciśnij Enter lub Szukaj.');
            }
        }, 250);
    });
}
