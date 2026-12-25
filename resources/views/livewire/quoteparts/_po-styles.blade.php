{{-- Стили блока позиции «Актуализации цен» (pa-*): сам раздел и карточка заявки → «Поставщики» (PriceOffers, режим заявки). --}}
    <style>
        .pa{--pa-cols:minmax(120px,180px) 104px 104px minmax(0,1fr) 172px;display:flex;flex-direction:column;gap:16px;font-size:13px;color:var(--fg-1)}
        .pa .tnum{font-feature-settings:'tnum'}
        .pa-strip{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--bg-surface-2)}
        .pa-search{display:flex;align-items:center;gap:8px;height:28px;padding:0 10px;border:1px solid var(--border-strong);border-radius:6px;background:var(--bg-surface);flex:0 1 280px;min-width:180px;color:var(--fg-3)}
        .pa-search input{flex:1;min-width:0;border:0;background:transparent;font-size:12px;outline:none;box-shadow:none;padding:0}
        .pa-seg{display:flex;padding:2px;border:1px solid var(--border);border-radius:6px;background:var(--bg-app)}
        .pa-seg button{height:24px;padding:0 10px;border:0;border-radius:4px;font-size:12px;font-weight:500;cursor:pointer;background:transparent;color:var(--fg-2);display:flex;align-items:center;gap:6px;white-space:nowrap}
        .pa-seg button.on{background:var(--bg-surface);color:var(--fg-1);box-shadow:var(--shadow-sm),0 0 0 1px var(--border)}
        .pa-seg button .n{font-family:var(--font-mono);font-size:11px;color:var(--fg-3)}
        .pa-section{display:flex;flex-direction:column;gap:10px}
        .pa-sec-head{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
        .pa-sec-head h2{margin:0;font-size:16px;font-weight:600}
        .pa-count{padding:1px 8px;border-radius:999px;font-size:12px;font-weight:600;font-feature-settings:'tnum'}
        .pa-count.ok{background:var(--status-ok-bg);color:var(--status-ok-fg)}
        .pa-count.attn{background:var(--status-attn-bg);color:var(--status-attn-fg)}
        .pa-sec-hint{font-size:12px;color:var(--fg-3);flex:1 1 320px}
        .pa-table{background:var(--bg-surface);border:1px solid var(--border);border-radius:8px;overflow:hidden}
        .pa-grid{display:grid;grid-template-columns:var(--pa-cols);gap:12px}
        .pa-colhead{align-items:center;height:32px;padding:0 16px 0 20px;border-bottom:1px solid var(--border-strong);font-size:12px;font-weight:500;color:var(--fg-3)}
        .pa-pos{border-bottom:1px solid var(--border-strong);box-shadow:inset 4px 0 0 var(--pa-bar)}
        .pa-pos:last-child{border-bottom:0}
        .pa-pos.is-ready{--pa-bar:var(--emerald-600);--pa-head:var(--emerald-50);--pa-head-bd:oklch(88% 0.06 155);--pa-ans-bg:var(--emerald-600);--pa-ans-fg:#fff}
        .pa-pos.is-wait{--pa-bar:var(--neutral-400);--pa-head:var(--neutral-100);--pa-head-bd:var(--border);--pa-ans-bg:var(--bg-surface);--pa-ans-fg:var(--fg-2)}
        .pa-pos.is-refused{--pa-bar:var(--red-600);--pa-head:var(--red-50);--pa-head-bd:oklch(88% 0.06 25);--pa-ans-bg:var(--red-600);--pa-ans-fg:#fff}
        .pa-pos.is-new{--pa-bar:var(--amber-600);--pa-head:oklch(98% 0.02 85);--pa-head-bd:oklch(88% 0.07 85);--pa-ans-bg:var(--bg-surface);--pa-ans-fg:var(--fg-2)}
        /* Карточка заявки: свёрнутая позиция — белая, раскрытая — с фоном своего состояния (25.12.2026). */
        .pa-pos.can-fold:not(.is-open){--pa-head:var(--bg-surface);--pa-head-bd:transparent}
        .pa-pos.can-fold:not(.is-open):is(.is-wait,.is-new){--pa-ans-bg:var(--neutral-100)}
        /* Предложения раскрытой — на очень светлом сером, шапка — на тон темнее: видно, где они кончаются и начинается следующая позиция. */
        .pa-pos.is-wait.is-open{--pa-head-bd:var(--border-strong)}
        .pa-head{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:center;padding:12px 16px 12px 20px;background:var(--pa-head);border-bottom:1px solid var(--pa-head-bd);font-size:12px}
        .pa-head-main{display:flex;align-items:center;gap:8px;flex-wrap:wrap;min-width:0}
        .pa-head-side{display:flex;flex-direction:column;align-items:stretch;gap:2px;min-width:172px}
        .pa-side-row{display:flex;align-items:center;justify-content:flex-end;gap:6px}
        .pa-side-row>.pa-export{flex:0 0 172px}
        .pa-stop{flex:0 0 28px;display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;padding:0;border-radius:6px;border:1px solid var(--red-600);background:var(--red-50);color:var(--red-600);box-shadow:var(--shadow-sm);cursor:pointer;transition:background 120ms,color 120ms}
        .pa-stop:hover{background:var(--red-600);color:#fff}
        .pa-stop[disabled]{opacity:.45;cursor:wait}
        .pa-sku{display:inline-flex;align-items:center;gap:4px;padding:0;border:0;background:none;cursor:pointer;font-family:var(--font-mono);font-size:13px;font-weight:700;color:var(--sky-700)}
        .pa-name{font-size:14px;font-weight:600;color:var(--fg-1)}
        .pa-answered{padding:1px 8px;border-radius:999px;font-weight:500;white-space:nowrap;background:var(--pa-ans-bg);color:var(--pa-ans-fg)}
        .pa-dim{color:var(--fg-3);white-space:nowrap}
        .pa-last{display:inline-flex;align-items:baseline;gap:6px;flex-wrap:wrap;min-width:0}
        .pa-export{display:inline-flex;align-items:center;justify-content:center;gap:6px;height:28px;padding:0 10px;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap;border:1px solid var(--emerald-700);background:var(--emerald-600);color:#fff;box-shadow:var(--shadow-sm);transition:background 120ms}
        .pa-export:hover{background:var(--emerald-700)}
        .pa-export[disabled]{opacity:.45;cursor:not-allowed;box-shadow:none}
        .pa-export[disabled]:hover{background:var(--emerald-600)}
        .pa-export.is-in{cursor:default;box-shadow:none;border-color:var(--emerald-600)}
        .pa-export.is-in:hover{background:var(--emerald-600)}
        .pa-reopen{padding:6px 20px;border-bottom:1px solid var(--border);font-size:12px;color:var(--fg-2);background:var(--bg-surface)}
        .pa-card{padding:12px 16px;background:var(--bg-app);border-bottom:1px solid var(--border)}
        .pa-offer{border-top:1px solid var(--border);background:var(--bg-surface)}
        .pa-fold > .pa-offer:first-child,.pa-head + .pa-offer,.pa-reopen + .pa-offer,.pa-card + .pa-offer{border-top:0}
        .pa-minor{display:flex;justify-content:center;gap:2px}
        .pa-minor .pa-btn{flex:1 1 0;min-width:0;padding:0 2px}
        .pa-add{display:flex;padding:8px 16px 8px 20px;border-top:1px solid var(--border-subtle);background:var(--bg-surface)}
        .pa-fold > :is(.pa-offer,.pa-add,.pa-reopen){background:color-mix(in oklab,var(--neutral-100) 60%,var(--neutral-0))}
        .pa-fold > :is(.pa-offer,.pa-add){border-top-color:var(--border-strong)}
        .pa-pos .pa-fold :is(.pa-pill-neutral,.pa-state.is-neutral){background:var(--bg-surface)}
        .pa-offer.is-open,.pa-fold > .pa-offer.is-open{background:var(--bg-selected)}
        .pa-row{align-items:start;padding:10px 16px 10px 20px}
        .pa-col{display:flex;flex-direction:column;gap:2px;min-width:0}
        .pa-who{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
        .pa-sup{font-weight:600}
        .pa-meta{font-size:12px;color:var(--fg-3);font-feature-settings:'tnum'}
        .pa-link{align-self:flex-start;padding:0;border:0;background:none;font-size:12px;color:var(--sky-700);cursor:pointer}
        .pa-link:hover{text-decoration:underline}
        .pa-pill{padding:0 6px;border-radius:999px;font-size:11px;font-weight:600;white-space:nowrap}
        .pa-pill-ok{background:var(--status-ok-bg);color:var(--status-ok-fg)}
        .pa-pill-over{background:var(--status-overdue-bg);color:var(--status-overdue-fg)}
        .pa-pill-attn{background:var(--status-attn-bg);color:var(--status-attn-fg)}
        .pa-pill-info{background:var(--status-info-bg);color:var(--status-info-fg)}
        .pa-pill-neutral{background:var(--status-neutral-bg);color:var(--status-neutral-fg)}
        .pa-pill-new{border:1px solid oklch(82% 0.1 80);background:var(--bg-surface);color:var(--amber-700)}
        .pa-price{text-align:right;align-items:flex-end}
        .pa-kind{padding:0 6px;border:1px solid;border-radius:4px;font-size:11px;font-weight:600;white-space:nowrap}
        .pa-kind.is-orig{background:var(--status-ok-bg);color:var(--status-ok-fg);border-color:oklch(85% 0.07 155)}
        .pa-kind.is-dev{background:var(--status-attn-bg);color:var(--status-attn-fg);border-color:oklch(85% 0.08 75)}
        .pa-amount{font-weight:600;font-size:14px;font-feature-settings:'tnum';white-space:nowrap}
        .pa-from{font-weight:400;font-size:11px;color:var(--fg-3)}
        .pa-terms{font-size:12px;color:var(--fg-2);font-feature-settings:'tnum'}
        .pa-terms span{white-space:nowrap}
        .pa-note{font-size:12px;color:var(--fg-2);text-wrap:pretty;overflow-wrap:anywhere}
        .pa-input{height:28px;box-sizing:border-box;border:1px solid var(--border);border-radius:6px;padding:0 8px;font-size:12px;background:var(--bg-surface);min-width:0;width:100%;outline:none}
        .pa-input:focus{border-color:var(--sky-500);box-shadow:0 0 0 2px var(--ring)}
        .pa-decide{align-items:stretch;gap:4px}
        .pa-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;height:28px;padding:0 10px;border-radius:6px;font-size:12px;font-weight:500;cursor:pointer;white-space:nowrap;border:1px solid transparent;background:transparent;transition:background 120ms,color 120ms}
        .pa-btn-accent{background:var(--accent);border-color:var(--accent);color:#fff;font-weight:600}
        .pa-btn-accent:hover{background:var(--accent-600)}
        .pa-btn-secondary{background:var(--bg-surface);border-color:var(--border-strong);color:var(--fg-1)}
        .pa-btn-secondary:hover{background:var(--bg-hover)}
        .pa-btn-secondary.is-on{background:var(--sky-50);border-color:var(--sky-500);color:var(--sky-700)}
        .pa-btn-ghost{color:var(--fg-3)}
        .pa-btn-ghost:hover{background:var(--bg-hover);color:var(--fg-1)}
        .pa-btn-link{align-self:flex-end;color:var(--sky-700);padding:0 8px}
        .pa-btn-link:hover{background:var(--bg-hover)}
        .pa-state{align-self:flex-end;max-width:100%;box-sizing:border-box;display:inline-flex;align-items:center;gap:6px;min-height:22px;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:500;text-align:right}
        .pa-state .dot{width:6px;height:6px;border-radius:999px;background:currentColor;flex:none}
        .pa-state.is-ok{background:var(--status-ok-bg);color:var(--status-ok-fg)}
        .pa-state.is-neutral{background:var(--status-neutral-bg);color:var(--status-neutral-fg)}
        .pa-state.is-info{background:var(--status-info-bg);color:var(--status-info-fg)}
        .pa-thread{margin:0 16px 14px 20px;padding:12px;border:1px solid var(--border-strong);border-radius:8px;background:var(--bg-surface)}
        .pa-empty{padding:32px 16px;text-align:center;color:var(--fg-3)}
        .pa-bar{position:sticky;bottom:0;z-index:10;display:flex;align-items:center;gap:16px;flex-wrap:wrap;padding:10px 16px;background:var(--bg-surface);border:1px solid var(--border);border-radius:8px 8px 0 0;box-shadow:0 -4px 12px -6px rgba(15,18,23,0.08)}
        .pa-progress{height:4px;border-radius:999px;background:var(--bg-surface-2);overflow:hidden;width:280px;max-width:100%}
        .pa-progress div{height:100%;background:var(--emerald-600);transition:width 180ms}
        .pa-bar-btn{display:inline-flex;align-items:center;gap:8px;height:32px;padding:0 14px;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap}
        .pa-bar-btn[disabled]{opacity:.5;cursor:default}
        .pa-bar-btn.is-secondary{border:1px solid var(--border-strong);background:var(--bg-surface);color:var(--fg-1)}
        .pa-bar-btn.is-secondary:not([disabled]):hover{background:var(--bg-hover)}
        .pa-bar-btn.is-primary{border:0;background:var(--accent);color:#fff}
        .pa-bar-btn.is-primary:not([disabled]):hover{background:var(--accent-600)}
        .pa-bar-add{height:32px;padding:0 12px;border:0;border-radius:6px;background:transparent;font-size:12px;font-weight:600;color:var(--emerald-700);cursor:pointer}
        .pa-bar-add:hover{background:var(--emerald-50)}
        /* Окошко у цены: «✎ цена для 1С», «⇄ пересчитать» — заголовок с крестиком, поля, кнопки. */
        .pa-pop{display:flex;flex-direction:column;gap:8px;width:208px;box-sizing:border-box;padding:10px 12px 12px;border:1px solid var(--border-strong);border-radius:8px;background:var(--bg-surface);box-shadow:var(--shadow-sm);text-align:left}
        .pa-pop-head{display:flex;align-items:center;justify-content:space-between;gap:8px}
        .pa-pop-title{font-size:12px;font-weight:600;color:var(--fg-1)}
        .pa-pop-x{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border:0;border-radius:4px;background:none;color:var(--fg-3);font-size:13px;line-height:1;cursor:pointer}
        .pa-pop-x:hover{background:var(--bg-hover);color:var(--fg-1)}
        .pa-pop-field{display:flex;align-items:center;gap:6px}
        .pa-pop-field .pa-input{flex:1;height:28px;text-align:right;font-feature-settings:'tnum'}
        .pa-pop-unit{font-size:12px;color:var(--fg-3);white-space:nowrap}
        .pa-pop-row{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12px;color:var(--fg-2);white-space:nowrap}
        .pa-pop-row .pa-input{width:52px;flex:none;height:26px;text-align:right}
        .pa-pop-actions{display:flex;align-items:center;justify-content:space-between;gap:6px}
        /* Окно «Внести цену поставщика» / «Перенести предложение» (OfferDialog). */
        .pa-modal{position:fixed;inset:0;z-index:60;display:flex;align-items:flex-start;justify-content:center;padding:6vh 16px 16px;background:rgba(15,18,23,.45);overflow-y:auto}
        .pa-dialog{width:100%;max-width:560px;display:flex;flex-direction:column;gap:14px;padding:16px 20px 20px;border-radius:10px;background:var(--bg-surface);box-shadow:0 16px 48px -12px rgba(15,18,23,.35);font-size:13px;color:var(--fg-1)}
        .pa-dialog h3{margin:0;font-size:16px;font-weight:600}
        .pa-dialog .pa-input{height:32px;font-size:13px}
        /* Фон поля сбрасывает стрелку списка (повторялась по всей ширине). */
        .pa-dialog select.pa-input{background-repeat:no-repeat;background-position:right 8px center;background-size:16px;padding-right:28px}
        .pa-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px}
        .pa-field{display:flex;flex-direction:column;gap:4px;min-width:0;font-size:12px;color:var(--fg-2)}
        .pa-list{border:1px solid var(--border);border-radius:6px;max-height:220px;overflow-y:auto}
        .pa-list button{display:block;width:100%;padding:7px 10px;border:0;border-top:1px solid var(--border-subtle);background:none;text-align:left;font-size:12.5px;color:var(--fg-1);cursor:pointer}
        .pa-list button:first-child{border-top:0}
        .pa-list button:hover{background:var(--bg-hover)}
        .pa-picked{display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:32px;padding:4px 10px;border:1px solid var(--border);border-radius:6px;background:var(--bg-surface-2);font-size:13px;color:var(--fg-1)}
        .pa-err{font-size:12px;color:var(--red-600)}
    </style>
