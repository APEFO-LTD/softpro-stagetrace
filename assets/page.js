(() => {
  const box = document.getElementById('softpro-stagetrace');
  if (!box) return;
  const tick = box.querySelector('#st-tick');
  if (tick) {
    const form = tick.closest('form'), status = box.querySelector('#st-progress');
    let busy = 0;
    const run = async () => {
      try {
        const body = new FormData(form);
        body.set('softpro_stagetrace[action]', 'tick');
        const res = await fetch(form.action, {method: 'POST',body,credentials:'same-origin',cache:'no-store'});
        const out = await res.json();
        // Another tab, WP-Cron or the command line holds the lock for a few seconds.
        if (res.status === 409 && ++busy < 20) {setTimeout(run, 1500); return;}
        if (!out.success) {status.textContent = out.data.message; return;}
        busy = 0;
        const d = out.data;
        status.textContent = [d.phase,d.rows+' '+tick.dataset.rows,d.requests+' '+tick.dataset.requests,d.coverage.traces].filter(Boolean).join(' · ');
        if (d.status === 'running' || d.status === 'queued') setTimeout(run, Math.max(450,d.wait*1000));
        else window.location.reload();
      } catch { status.textContent=tick.dataset.error; }
    };
    setTimeout(run, 250);
  }
  const rows = [...box.querySelectorAll('article[data-level]')], pager = box.querySelector('#st-pager');
  if (!rows.length || !pager) return;
  let page=0, filter='all';
  function draw(){
    const visible=rows.filter(row=>filter==='all'||filter===row.dataset.level);
    rows.forEach(row=>row.hidden=true);
    visible.slice(10*page,10*page+10).forEach(row=>row.hidden=false);
    pager.hidden=visible.length<=10;
    pager.querySelector('span').textContent=(page+1)+' / '+Math.ceil(visible.length/10);
    pager.querySelector('#st-prev').disabled=page===0;
    pager.querySelector('#st-next').disabled=(page+1)*10>=visible.length;
    box.querySelectorAll('[data-show]').forEach(b=>b.setAttribute('aria-pressed',String(filter===b.dataset.show)));
  }
  box.querySelectorAll('[data-show]').forEach(b=>b.addEventListener('click',()=>{filter=b.dataset.show;page=0;draw();}));
  pager.querySelector('#st-prev').onclick=()=>{page--;draw();};
  pager.querySelector('#st-next').onclick=()=>{page++;draw();};
  draw();
})();
