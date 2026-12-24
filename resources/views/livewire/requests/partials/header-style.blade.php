{{-- Вид шапки заявки. Одним блоком: новые классы Tailwind без сборки не работают. Размер текста — не меньше 12px (design/README.md). --}}
<style>
.rh{margin-bottom:16px;font-size:13px;color:var(--fg-1)}
.rh-top{display:flex;flex-wrap:wrap;align-items:flex-start;gap:12px 24px;padding:16px 20px 14px}
.rh-main{flex:1 1 460px;min-width:0}
.rh-line{display:flex;flex-wrap:wrap;align-items:center;gap:4px 12px;font-size:12px;color:var(--fg-2)}
.rh h1{margin:6px 0;font-size:20px;line-height:1.3;font-weight:600;letter-spacing:-.005em;overflow-wrap:anywhere;text-wrap:pretty}
.rh h1 small{font-size:14px;font-weight:400;color:var(--fg-2);letter-spacing:0;white-space:nowrap}
.rh-line.is-client{font-size:13px}
.rh-link{padding:0;border:0;background:none;color:var(--sky-700);cursor:pointer;font-size:inherit;text-align:left}
.rh-link:hover{text-decoration:underline}
.rh-code{display:inline-flex;align-items:center;gap:6px;padding:0;border:0;background:none;font-family:var(--font-mono);font-size:13px;font-weight:600;color:var(--fg-1);cursor:copy}
.rh-code svg{color:var(--fg-3)}
.rh-code:hover svg{color:var(--sky-700)}
.rh-acts{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:8px;margin-left:auto}
.rh-bar{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px 28px;padding:10px 20px;border-top:1px solid var(--border-subtle);background:var(--bg-app)}
.rh-set{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.rh .act-i{flex:none}
.rh .btn .act-i{color:var(--fg-3)}
.rh .btn-primary .act-i,.rh .rh-go .act-i,.rh-bar [class*="is-"] .act-i{color:inherit}
.rh-link .act-i{display:inline-block;vertical-align:-2.5px;margin-right:4px}
.rh-bar .btn{height:30px;padding:0 11px}
.rh-bar .is-ok{--t:var(--emerald-700);--b:var(--emerald-50);--l:var(--emerald-600)}
.rh-bar .is-bad{--t:var(--red-700);--b:var(--red-50);--l:var(--red-500)}
.rh-bar .is-info{--t:var(--sky-700);--b:var(--sky-50);--l:var(--sky-600)}
.rh-bar .is-calm{--t:var(--violet-700);--b:var(--violet-50);--l:var(--violet-600)}
.rh-bar .is-warn{--t:var(--amber-700);--b:var(--amber-50);--l:var(--amber-600)}
.rh-bar .btn[class*="is-"]{color:var(--t);background:var(--b);border-color:color-mix(in oklab,var(--l) 40%,var(--bg-surface))}
.rh-bar .btn[class*="is-"]:hover:not(:disabled){background:color-mix(in oklab,var(--l) 16%,var(--bg-surface))}
.rh-more{position:relative}
.rh-menu{position:absolute;z-index:40;top:calc(100% + 4px);left:0;min-width:250px;padding:4px 0;border:1px solid var(--border);border-radius:6px;background:var(--bg-surface);box-shadow:var(--shadow-md);font-size:13px}
.rh-menu button{display:flex;align-items:center;gap:9px;box-sizing:border-box;width:100%;padding:7px 14px;border:0;background:none;text-align:left;color:var(--fg-1);cursor:pointer}
.rh-menu .act-i{color:var(--fg-3)}
.rh-menu [class*="is-"] .act-i{color:var(--t)}
.rh-menu button:hover{background:var(--bg-hover)}
.rh-menu hr{margin:4px 0;border:0;border-top:1px solid var(--border-subtle)}
.rh-facts{display:flex;flex-wrap:wrap;gap:12px 36px;padding:12px 20px;border-top:1px solid var(--border-subtle)}
.rh-f{display:flex;flex-direction:column;gap:3px;min-width:0}
.rh-l{font-size:12px;color:var(--fg-2)}
.rh-v{display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px;min-height:22px;font-weight:500}
.rh-v small{font-size:12px;font-weight:400;color:var(--fg-2)}
.rh .chip{font-size:12px}
.rh-links{display:flex;flex-wrap:wrap;gap:4px 20px;padding:10px 20px;border-top:1px solid var(--border-subtle);font-size:12px;color:var(--fg-2)}
.rh-lg{display:inline-flex;flex-wrap:wrap;align-items:center;gap:3px 6px}
.rh-tag{display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:999px;background:var(--bg-app);font-weight:500;color:var(--fg-2)}
.rh-tag.is-sticky{background:var(--violet-50);color:var(--violet-700)}
.rh-tag.is-twin{background:var(--amber-50);color:var(--amber-700)}
.rh-links a{font-family:var(--font-mono);color:var(--sky-700);white-space:nowrap}
.rh-links a:hover{text-decoration:underline}
.rh-links a.is-closed{color:var(--fg-3)}
.rh-notes{overflow:hidden;border-radius:0 0 5px 5px}
.rh-note{padding:10px 20px;border-top:1px solid var(--border)}
.rh-note.is-warn{background:color-mix(in oklab,var(--amber-50) 55%,var(--bg-surface))}
.rh-note.is-ok{background:color-mix(in oklab,var(--emerald-50) 55%,var(--bg-surface))}
.rh-note.is-bad{background:color-mix(in oklab,var(--red-50) 55%,var(--bg-surface))}
.rh-note.is-info{background:color-mix(in oklab,var(--sky-50) 55%,var(--bg-surface))}
.rh-note.is-calm{background:var(--bg-app)}
.rh-note-h{font-weight:600}
.rh-row{display:flex;flex-wrap:wrap;align-items:center;gap:6px 16px}
.rh-row+.rh-row{margin-top:8px;padding-top:8px;border-top:1px solid var(--border)}
.rh-note-h+.rh-row{margin-top:6px}
.rh-t{flex:1 1 380px;min-width:0;line-height:1.45;overflow-wrap:anywhere}
.rh-t p{margin:1px 0 0;font-size:12px;color:var(--fg-2)}
.rh-b{display:flex;flex-wrap:wrap;gap:6px}
.rh-go{border-color:var(--sky-700)!important;color:var(--sky-700)}
.rh-in{box-sizing:border-box;width:140px;height:26px;padding:0 8px;border:1px solid var(--amber-600);border-radius:6px;background:var(--bg-surface);font-family:var(--font-mono);font-size:12px;color:var(--fg-1)}
.rh-in:focus{outline:none;border-color:var(--sky-500);box-shadow:0 0 0 3px var(--ring)}
.rh-link:focus-visible,.rh-code:focus-visible,.rh-menu button:focus-visible{outline:none;border-radius:4px;box-shadow:0 0 0 3px var(--ring)}
</style>
