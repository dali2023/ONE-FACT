(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const cfg = JSON.parse($('posConfig').textContent);
  const csrf = JSON.parse($('posCsrf').textContent);
  const DEC = cfg.decimals ?? 2;
  const tol = 0.5 * 10 ** -DEC;
  const MODE = cfg.mode || 'half_up';
  const fmt = (v) => Number(v).toLocaleString('fr-FR', { minimumFractionDigits: DEC, maximumFractionDigits: DEC });
  const money = (v) => fmt(v) + ' ' + (cfg.currency === 'EUR' ? '€' : cfg.currency);
  const norm = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

  let cart = [];            // {key,id,variant,name,price,qty,stock}
  let customer = null;      // {id,name,points}
  let redeem = 0;
  let category = 'Tous';
  const tilesByKey = Object.fromEntries(cfg.tiles.map((t) => [t.key, t]));
  const cats = ['Tous', ...Array.from(new Set(cfg.tiles.map((t) => t.category))).sort()];

  const toast = (msg, err) => {
    const t = $('toast'); t.textContent = msg; t.className = 'toast' + (err ? ' err' : ''); t.hidden = false;
    clearTimeout(toast.h); toast.h = setTimeout(() => { t.hidden = true; }, 2600);
  };
  const focusSearch = () => { if (!('ontouchstart' in window)) $('search').focus(); };

  /* ---------- catalogue ---------- */
  function renderCats() {
    $('cats').innerHTML = cats.map((c) => `<button type="button" data-c="${esc(c)}" class="${c === category ? 'on' : ''}">${esc(c)}</button>`).join('');
  }
  function renderGrid() {
    const q = norm($('search').value);
    const list = cfg.tiles.filter((t) => (category === 'Tous' || t.category === category) && (!q || norm(t.name + ' ' + t.sku + ' ' + (t.barcode || '')).includes(q)));
    $('grid').innerHTML = list.slice(0, 300).map((t) => {
      const out = t.stock !== null && t.stock <= 0;
      return `<button type="button" class="tile${out ? ' out' : ''}" data-k="${t.key}"><span class="n">${esc(t.name)}</span><span class="p"><span class="s${out ? ' low' : ''}">${t.stock === null ? 'Service' : (out ? 'Rupture' : 'Stock ' + t.stock)}</span><b>${fmt(t.price)}</b></span></button>`;
    }).join('') || '<div class="empty">Aucun article.</div>';
  }

  /* ---------- panier ---------- */
  let gdisc = 0;            // remise ticket (%)
  const r2 = (x) => Math.round((x + Number.EPSILON) * 100) / 100;     // pourcentages (2 décimales)
  // Arrondi des montants : mêmes décimales (2 ou 3) et même mode que le serveur (AmountService).
  const rnd = (x) => {
    const f = 10 ** DEC; const sg = x < 0 ? -1 : 1; const v = Math.abs(x) * f;
    let r;
    if (MODE === 'up') r = Math.ceil(Math.round(v * 1e9) / 1e9 - 1e-9);
    else if (MODE === 'down') r = Math.floor(Math.round(v * 1e9) / 1e9 + 1e-9);
    else if (MODE === 'half_even') { const fl = Math.floor(v + 1e-9); const d = v - fl; r = Math.abs(d - 0.5) < 1e-9 ? (fl % 2 === 0 ? fl : fl + 1) : Math.round(v); }
    else r = Math.round(v + 1e-9);
    return sg * r / f;
  };
  const effDisc = (l) => r2(100 - (100 - (l.disc || 0)) * (100 - gdisc) / 100);
  // Même arithmétique que le serveur (remise, HT, TVA arrondis à 2 décimales).
  const lineTtc = (l) => { const gross = l.qty * l.ht; const ht = rnd(gross - rnd(gross * effDisc(l) / 100)); return rnd(ht + rnd(ht * l.tax / 100)); };
  const subtotal = () => cart.reduce((s, l) => s + lineTtc(l), 0);
  const redeemValue = () => (cfg.loyalty ? redeem * cfg.loyalty.perPoint : 0);
  const total = () => Math.max(0, subtotal() - redeemValue());
  function add(t, qty = 1) {
    const l = cart.find((x) => x.key === t.key);
    if (l) l.qty += qty; else cart.push({ key: t.key, id: t.id, variant: t.variant, name: t.name, price: t.price, ht: t.ht, tax: t.tax, qty, stock: t.stock, disc: 0 });
    renderCart();
  }
  function renderCart() {
    $('lines').innerHTML = cart.length ? cart.map((l, i) => `
      <div class="line"><div><div class="nm">${esc(l.name)}</div><div class="unit">${fmt(l.price)} × ${l.qty}${effDisc(l) > 0 ? ' <b style="color:#b45309">−' + effDisc(l) + ' %</b>' : ''}${l.stock !== null && l.qty > l.stock ? ' <b style="color:#b91c1c">· stock insuffisant</b>' : ''}</div></div><div class="amt">${fmt(lineTtc(l))}</div>
        <div class="qty" style="grid-column:1/3"><button type="button" data-a="dec" data-i="${i}">−</button><button type="button" class="q" data-a="qty" data-i="${i}">${l.qty}</button><button type="button" data-a="inc" data-i="${i}">+</button><button type="button" class="q" data-a="disc" data-i="${i}">% ${l.disc ? l.disc : ''}</button><button type="button" class="rm" data-a="rm" data-i="${i}">🗑</button></div></div>`).join('')
      : '<div class="empty">Touchez un article ou scannez un code-barres</div>';
    $('count').textContent = cart.reduce((s, l) => s + l.qty, 0);
    $('total').textContent = money(total());
    $('gdiscTxt').textContent = gdisc > 0 ? '−' + gdisc + ' %' : 'Remise ticket';
    $('redeemRow').hidden = !(redeem > 0);
    $('redeemTxt').textContent = redeem + ' pts (−' + money(redeemValue()) + ')';
    $('btnPay').disabled = cart.length === 0;
    renderReco();
    $('custName').textContent = customer ? customer.name : 'Client comptoir';
  }
  // Suggestions « souvent achetés avec » (règles d'association calculées sur les factures)
  function renderReco() {
    const el = $('reco'); const inCart = new Set(cart.map((l) => l.key));
    const seen = new Set(); const out = [];
    cart.forEach((l) => (cfg.reco[l.id] || []).forEach((k) => { if (!inCart.has(k) && !seen.has(k) && tilesByKey[k]) { seen.add(k); out.push(tilesByKey[k]); } }));
    el.hidden = out.length === 0;
    el.innerHTML = out.length ? '<b>Souvent achetés avec :</b>' + out.slice(0, 4).map((t) => `<button type="button" data-r="${t.key}">+ ${esc(t.name)}</button>`).join('') : '';
  }
  $('reco').addEventListener('click', (e) => { const b = e.target.closest('[data-r]'); if (b) add(tilesByKey[b.dataset.r]); });
  function reset() { cart = []; customer = null; redeem = 0; gdisc = 0; $('search').value = ''; renderGrid(); renderCart(); focusSearch(); }

  /* ---------- modale ---------- */
  const modal = (html) => { $('modalCard').innerHTML = html; $('modal').hidden = false; };
  const closeModal = () => { $('modal').hidden = true; $('modalCard').innerHTML = ''; focusSearch(); };
  const padHtml = () => '<div class="pad">' + ['7', '8', '9', '4', '5', '6', '1', '2', '3', ',', '0', '⌫'].map((k) => `<button type="button" data-p="${k}">${k}</button>`).join('') + '</div>';
  function bindPad(root, get, set) {
    root.querySelectorAll('[data-p]').forEach((b) => b.addEventListener('click', () => {
      let v = get(); const k = b.dataset.p;
      if (k === '⌫') v = v.slice(0, -1);
      else if (k === ',') { if (!v.includes(',')) v += v === '' ? '0,' : ','; }
      else v = (v === '0' ? '' : v) + k;
      set(v.slice(0, 9));
    }));
  }
  const num = (s) => parseFloat(String(s).replace(',', '.')) || 0;

  function padModal(title, initial, onOk, integer) {
    let v = '';
    modal(`<h2>${esc(title)}</h2><div class="disp" id="pd">${esc(initial)}</div>${padHtml()}<div class="mrow" style="margin-top:12px"><button class="btn" id="pc" type="button">Annuler</button><button class="btn ok" id="po" type="button" style="flex:1">Valider</button></div>`);
    const root = $('modalCard'); const d = $('pd');
    bindPad(root, () => v, (x) => { v = integer ? x.replace(',', '') : x; d.textContent = v || '0'; });
    if (integer) root.querySelector('[data-p=","]').disabled = true;
    $('pc').onclick = closeModal;
    $('po').onclick = () => { const n = num(v); closeModal(); onOk(n); };
  }

  /* ---------- clients ---------- */
  function customerModal() {
    const draw = (q) => {
      const l = cfg.customers.filter((c) => !q || norm(c.name + ' ' + c.code).includes(norm(q))).slice(0, 40);
      $('clist').innerHTML = `<button class="item" type="button" data-id="0"><span>Client comptoir</span></button>` + l.map((c) => `<button class="item" type="button" data-id="${c.id}"><span>${esc(c.name)} <small>${esc(c.code)}</small></span>${cfg.loyalty ? `<b>${c.points} pts</b>` : ''}</button>`).join('');
    };
    modal(`<h2>Client</h2><input id="cq" type="search" placeholder="Rechercher un client…" style="width:100%;height:52px;font-size:18px;border:2px solid #cbd5e1;border-radius:12px;padding:0 14px;margin-bottom:8px"><div class="list" id="clist"></div>
      ${customer && cfg.loyalty ? `<div class="mrow" style="margin-top:10px"><button class="btn pri" id="rd" type="button">Utiliser des points (${customer.points} dispo)</button></div>` : ''}<div class="mrow" style="margin-top:10px"><button class="btn" id="cc" type="button">Fermer</button></div>`);
    draw('');
    $('cq').addEventListener('input', (e) => draw(e.target.value));
    $('clist').addEventListener('click', (e) => {
      const b = e.target.closest('[data-id]'); if (!b) return;
      customer = cfg.customers.find((c) => String(c.id) === b.dataset.id) || null; redeem = 0; renderCart(); closeModal();
    });
    $('cc').onclick = closeModal;
    const rd = $('rd');
    if (rd) rd.onclick = () => padModal('Points à utiliser (max ' + customer.points + ')', '0', (n) => {
      redeem = Math.min(Math.floor(n), customer.points); renderCart();
    }, true);
  }

  /* ---------- encaissement ---------- */
  function payModal() {
    const due = rnd(total());
    let method = Object.keys(cfg.methods).includes('especes') ? 'especes' : Object.keys(cfg.methods)[0];
    let buf = '';
    const tenders = {};
    const paid = () => Object.values(tenders).reduce((s, v) => s + v, 0);
    const draw = () => {
      const rest = rnd(due - paid());
      const entered = num(buf);
      $('pdisp').textContent = buf === '' ? '0' : buf;
      $('prest').textContent = rest > 0 ? money(rest) : '0,00';
      const cashOver = tenders.especes ? Math.max(0, rnd(paid() - due)) : 0;
      $('pchg').textContent = money(cashOver);
      $('pchg').parentElement.hidden = !(paid() > due);
      $('tlist').innerHTML = Object.entries(tenders).map(([m, v]) => `<div class="tender"><span>${esc(cfg.methods[m])}</span><b>${money(v)} <button type="button" class="btn danger" data-rm="${m}" style="min-height:34px;padding:0 10px">✕</button></b></div>`).join('');
      $('pok').disabled = !(paid() + tol >= due);
      $('padd').disabled = entered <= 0;
      document.querySelectorAll('[data-m]').forEach((b) => b.classList.toggle('on', b.dataset.m === method));
    };
    modal(`<h2>Encaissement — ${money(due)}</h2><div class="split"><div>
        <div class="methods">${Object.entries(cfg.methods).map(([k, l]) => `<button type="button" data-m="${k}">${esc(l)}</button>`).join('')}</div>
        <div class="disp" id="pdisp">0</div>${padHtml()}
        <div class="mrow" style="margin-top:8px"><button class="btn" data-q="exact" type="button">Exact</button>${[5, 10, 20, 50].map((n) => `<button class="btn" data-q="${n}" type="button">${n}</button>`).join('')}</div>
      </div><div class="sum"><div class="r"><span>À payer</span><b>${money(due)}</b></div><div id="tlist"></div><div class="r big"><span>Reste</span><b id="prest" class="bad"></b></div>
        <div class="r big"><span>À rendre</span><b id="pchg" class="good"></b></div>
        <div class="mrow" style="margin-top:12px"><button class="btn pri" id="padd" type="button" style="flex:1">Ajouter ce règlement</button></div>
        <div class="mrow" style="margin-top:8px"><button class="btn" id="pcancel" type="button">Retour</button><button class="btn ok" id="pok" type="button" style="flex:1">Valider la vente</button></div></div></div>`);
    const root = $('modalCard');
    bindPad(root, () => buf, (x) => { buf = x; draw(); });
    root.addEventListener('click', (e) => {
      const m = e.target.closest('[data-m]'); if (m) { method = m.dataset.m; draw(); }
      const q = e.target.closest('[data-q]');
      if (q) { const rest = Math.max(0, due - paid()); buf = q.dataset.q === 'exact' ? String(rnd(rest)).replace('.', ',') : q.dataset.q; draw(); }
      const r = e.target.closest('[data-rm]'); if (r) { delete tenders[r.dataset.rm]; draw(); }
    });
    $('padd').onclick = () => { const n = num(buf); if (n > 0) { tenders[method] = (tenders[method] || 0) + n; buf = ''; draw(); } };
    $('pcancel').onclick = closeModal;
    $('pok').onclick = async () => {
      if (num(buf) > 0 && paid() + tol < due) { tenders[method] = (tenders[method] || 0) + num(buf); }
      $('pok').disabled = true;
      try {
        const res = await fetch('/caisse/tactile/vente', {
          method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify({ _token: csrf, customer: customer ? customer.id : null, redeem, items: cart.map((l) => ({ product: l.id, variant: l.variant, qty: l.qty, discount: effDisc(l) })), tenders }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Erreur lors de l’encaissement.');
        done(data);
      } catch (err) { toast(err.message, true); draw(); }
    };
    draw();
  }
  function done(d) {
    modal(`<div class="done"><div class="ok-ico">✅</div><h2>Vente enregistrée</h2><div>Ticket <b>${esc(d.number)}</b> · ${money(d.total)}</div>
      ${d.change > 0 ? `<div>Monnaie à rendre</div><div class="chg">${money(d.change)}</div>` : ''}
      <div class="mrow" style="justify-content:center;margin-top:14px"><a class="btn pri" href="${esc(d.ticket)}" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;text-decoration:none">🖨 Imprimer le ticket</a><a class="btn" href="${esc(d.url)}" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;text-decoration:none;color:inherit">Facture</a><button class="btn ok" id="dn" type="button">Nouveau ticket</button></div></div>`);
    $('dn').onclick = () => { closeModal(); reset(); refreshStock(d); };
    // Mise à jour locale du stock affiché
    cart.forEach((l) => { const t = tilesByKey[l.key]; if (t && t.stock !== null) t.stock = Math.max(0, t.stock - l.qty); });
  }
  const refreshStock = () => renderGrid();

  /* ---------- tickets en attente ---------- */
  const held = () => { try { return JSON.parse(localStorage.getItem(cfg.storageKey) || '[]'); } catch (e) { return []; } };
  const saveHeld = (l) => { localStorage.setItem(cfg.storageKey, JSON.stringify(l)); $('heldCount').textContent = l.length; };
  function holdCurrent() {
    if (!cart.length) return toast('Ticket vide.', true);
    const l = held(); l.push({ at: Date.now(), cart, customer, redeem, gdisc }); saveHeld(l); reset(); toast('Ticket mis en attente.');
  }
  function heldModal() {
    const l = held();
    modal(`<h2>Tickets en attente</h2><div class="list">${l.length ? l.map((h, i) => `<button class="item" type="button" data-h="${i}"><span>${new Date(h.at).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' })} · ${h.cart.length} ligne(s)${h.customer ? ' · ' + esc(h.customer.name) : ''}</span><b>${money(h.cart.reduce((s, x) => s + x.price * x.qty, 0))}</b></button>`).join('') : '<div class="empty">Aucun ticket en attente.</div>'}</div><div class="mrow" style="margin-top:10px"><button class="btn" id="hc" type="button">Fermer</button></div>`);
    $('hc').onclick = closeModal;
    $('modalCard').addEventListener('click', (e) => {
      const b = e.target.closest('[data-h]'); if (!b) return;
      if (cart.length && !confirm('Remplacer le ticket en cours ?')) return;
      const all = held(); const h = all.splice(+b.dataset.h, 1)[0]; saveHeld(all);
      cart = h.cart.map((l) => ({ ...l, ht: l.ht ?? (tilesByKey[l.key] || {}).ht, tax: l.tax ?? (tilesByKey[l.key] || {}).tax, disc: l.disc || 0 })).filter((l) => l.ht !== undefined); customer = h.customer; redeem = h.redeem; gdisc = h.gdisc || 0; renderCart(); closeModal();
    });
  }

  /* ---------- événements ---------- */
  $('cats').addEventListener('click', (e) => { const b = e.target.closest('[data-c]'); if (b) { category = b.dataset.c; renderCats(); renderGrid(); } });
  $('grid').addEventListener('click', (e) => { const b = e.target.closest('[data-k]'); if (b) add(tilesByKey[b.dataset.k]); });
  $('lines').addEventListener('click', (e) => {
    const b = e.target.closest('[data-a]'); if (!b) return; const i = +b.dataset.i; const l = cart[i];
    if (b.dataset.a === 'inc') l.qty += 1;
    else if (b.dataset.a === 'dec') { l.qty -= 1; if (l.qty <= 0) cart.splice(i, 1); }
    else if (b.dataset.a === 'rm') cart.splice(i, 1);
    else if (b.dataset.a === 'disc') return padModal('Remise sur la ligne (%, max ' + cfg.maxDiscount + ')', String(l.disc || 0), (n) => { l.disc = Math.min(cfg.maxDiscount, Math.max(0, r2(n))); renderCart(); });
    else if (b.dataset.a === 'qty') return padModal('Quantité — ' + l.name, String(l.qty), (n) => { if (n <= 0) cart.splice(i, 1); else l.qty = n; renderCart(); });
    renderCart();
  });
  $('search').addEventListener('input', renderGrid);
  $('search').addEventListener('keydown', (e) => {
    if (e.key !== 'Enter') return;
    const code = $('search').value.trim(); if (!code) return;
    const exact = cfg.tiles.find((t) => t.sku === code || t.barcode === code || (t.codes || []).includes(code));
    if (exact) { add(exact); $('search').value = ''; renderGrid(); }
    else { const vis = $('grid').querySelectorAll('[data-k]'); if (vis.length === 1) { add(tilesByKey[vis[0].dataset.k]); $('search').value = ''; renderGrid(); } else toast('Code « ' + code + ' » introuvable.', true); }
  });
  $('btnClear').onclick = () => { $('search').value = ''; renderGrid(); focusSearch(); };
  $('btnCustomer').onclick = customerModal;
  $('btnVoid').onclick = () => { if (cart.length && confirm('Vider le ticket ?')) reset(); };
  $('btnPay').onclick = payModal;
  $('btnGdisc').onclick = () => padModal('Remise sur tout le ticket (%, max ' + cfg.maxDiscount + ')', String(gdisc), (n) => { gdisc = Math.min(cfg.maxDiscount, Math.max(0, r2(n))); renderCart(); });
  $('btnHold').onclick = holdCurrent;
  $('btnHeld').onclick = heldModal;
  $('btnFull').onclick = () => { if (document.fullscreenElement) document.exitFullscreen(); else document.documentElement.requestFullscreen?.(); };
  $('modal').addEventListener('click', (e) => { if (e.target === $('modal') && !$('modalCard').querySelector('.done')) closeModal(); });

  renderCats(); renderGrid(); renderCart(); $('heldCount').textContent = held().length; focusSearch();
})();
