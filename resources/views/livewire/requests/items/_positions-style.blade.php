{{-- Вид списка позиций. Одним блоком, а не классами у каждой строки: новые классы Tailwind без сборки не работают, а
     инлайн-стили у 60 строк — лишний вес вкладки. Колонки общие у шапки, строк, вариантов и раскрытой позиции. --}}
<style>
.pos-grid{display:grid;grid-template-columns:46px 48px minmax(0,1fr) 76px minmax(0,1fr) 128px 112px 64px;column-gap:14px;align-items:center;padding:8px 16px}
.pos-head{padding-block:8px;border-bottom:1px solid var(--border);background:var(--bg-app);font-size:12px;font-weight:500;color:var(--fg-2)}
.pos-row{border-bottom:1px solid var(--border);scroll-margin-top:96px}
.pos-row.is-open{background:color-mix(in oklab,var(--bg-selected) 45%,var(--bg-surface))}
.pos-row.is-deleted>.pos-grid{opacity:.5}
.pos-r{text-align:right}
.pos-name{display:inline;padding:0;border:0;background:none;text-align:left;font-size:13px;line-height:1.35;font-weight:500;color:var(--fg-1);cursor:pointer;overflow-wrap:anywhere}
.pos-name:hover{color:var(--sky-700)}
.pos-meta{display:flex;flex-wrap:wrap;align-items:center;gap:2px 8px;margin-top:2px;font-size:12px;line-height:1.4;color:var(--fg-2)}
.pos-photo{position:relative;width:48px;height:48px;padding:0;border:1px solid var(--border);border-radius:6px;background:var(--bg-app);display:flex;align-items:center;justify-content:center;color:var(--fg-3)}
.pos-photo img{width:46px;height:46px;object-fit:cover;border-radius:5px;display:block}
.pos-count{position:absolute;right:-5px;bottom:-5px;min-width:18px;height:18px;padding:0 4px;border-radius:9px;background:var(--fg-2);color:#fff;font-size:11.5px;font-weight:600;line-height:18px;text-align:center}
.pos-none{grid-column:span 3;display:flex;align-items:center;gap:12px;min-width:0}
.pos-ico{display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border:0;border-radius:6px;background:none;color:var(--fg-2);cursor:pointer}
.pos-ico:hover{background:var(--bg-hover)}
.pos-ico:focus-visible,.pos-name:focus-visible,.pos-link:focus-visible,.pos-filter:focus-visible{outline:none;box-shadow:0 0 0 3px var(--ring)}
.pos-link{padding:2px 0;border:0;background:none;color:var(--sky-700);font-weight:500;cursor:pointer;text-align:left}
.pos-link:hover{text-decoration:underline}
.pos-sky{border-color:var(--sky-700)!important;color:var(--sky-700)}
.pos-skyfill{border-color:var(--sky-700)!important;background:var(--sky-700)!important;color:#fff}
.pos-filter{display:inline-flex;align-items:center;gap:6px;height:28px;padding:0 10px;border:1px solid var(--border-strong);border-radius:6px;background:var(--bg-surface);font-size:13px;font-weight:500;color:var(--fg-2);cursor:pointer}
.pos-filter.on{border-color:var(--sky-700);background:var(--sky-50);color:var(--sky-700)}
.pos-in{box-sizing:border-box;width:100%;padding:0 10px;height:32px;border:1px solid var(--border-strong);border-radius:6px;background:var(--bg-surface);font-size:13px;color:var(--fg-1)}
textarea.pos-in{height:auto;padding:7px 10px;line-height:1.4;resize:vertical;display:block}
.pos-in:focus{outline:none;border-color:var(--sky-500);box-shadow:0 0 0 3px var(--ring)}
.pos-in:disabled{background:var(--bg-app);color:var(--fg-2)}
.pos-lab{display:block;margin-bottom:4px;font-size:12px;font-weight:500;color:var(--fg-2)}
.pos-err{margin-top:4px;font-size:12px;color:var(--red-700)}
.pos-hint{font-size:12px;line-height:1.45;color:var(--fg-2)}
.pos-chip{display:inline-flex;align-items:center;min-height:28px;padding:3px 11px;border:1px solid var(--border-strong);border-radius:6px;background:var(--bg-surface);font-size:13px;font-weight:500;color:var(--fg-1);cursor:pointer;text-align:left}
.pos-chip:hover{background:var(--bg-hover)}
.pos-chip.on{border-color:var(--sky-700);background:var(--sky-50);color:var(--sky-700)}
.pos-menu{position:absolute;z-index:30;min-width:220px;padding:4px 0;border:1px solid var(--border);border-radius:6px;background:var(--bg-surface);box-shadow:var(--shadow-md);font-size:13px}
.pos-menu button,.pos-menu label{display:block;width:100%;padding:6px 12px;border:0;background:none;text-align:left;color:var(--fg-1);cursor:pointer}
.pos-menu button:hover,.pos-menu label:hover{background:var(--bg-hover)}
.pos-body [title*="опировать"]{flex:none}
@media (max-width:1100px){.pos-scroll{overflow-x:auto}.pos-scroll>.pos-body{min-width:960px}}
</style>
