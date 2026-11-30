'use strict';
/**
 * 📱 이 기기(브라우저) 저장소 — 휴대폰 등에서 노트를 서버가 아닌 이 브라우저(IndexedDB)에만 둔다.
 *
 * 화면(app.js)은 늘 api.php 와 이야기하는 것처럼 call() 을 부르고, 여기서 id·노트북 앞에 "b~" 가 붙은 요청만 가로채
 * 브라우저 안에서 처리한다(서버로는 한 글자도 가지 않음). 원격 서버(r1~)와 같은 "저장 위치 묶음" 하나로 보인다.
 *   노트 id  b~20261122-1a2b3c4d,  노트북 id  b~nb-1a2b3c4d
 * 켜고 끄기는 브라우저마다(사용자별): localStorage "rgronote.dev.<사용자>" = '1'
 *
 * 한계: 첨부(그림·파일)는 넣을 수 없다 · 브라우저 데이터를 지우면 함께 지워진다(서버로 옮겨 두면 안전) · 비밀 노트북 없음
 */
window.DevStore = (() => {
  const P = 'b~';
  const isDev = id => typeof id === 'string' && id.startsWith(P);
  let uid = '', dbp = null;

  const flagKey = () => 'rgronote.dev.' + uid;
  const on = () => { try { return !!uid && localStorage.getItem(flagKey()) === '1'; } catch { return false; } };

  function db() {
    if (dbp) return dbp;
    dbp = new Promise((res, rej) => {
      const r = indexedDB.open('rgronote-dev-' + uid, 1);
      r.onupgradeneeded = () => {
        const d = r.result;
        if (!d.objectStoreNames.contains('notes')) d.createObjectStore('notes', { keyPath: 'id' });
        if (!d.objectStoreNames.contains('nbs')) d.createObjectStore('nbs', { keyPath: 'id' });
      };
      r.onsuccess = () => res(r.result);
      r.onerror = () => { dbp = null; rej(new Error('이 기기 저장소를 열 수 없습니다 (브라우저의 사이트 데이터 저장이 막혔을 수 있음)')); };
    });
    return dbp;
  }
  const req = r => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error || new Error('이 기기 저장 실패')); });
  async function all(store) { return req((await db()).transaction(store).objectStore(store).getAll()); }
  async function one(store, id) { return req((await db()).transaction(store).objectStore(store).get(id)); }
  /** 한 묶음으로 쓰기(중간에 실패하면 모두 취소): fn(노트 저장소, 노트북 저장소) */
  async function write(fn) {
    const t = (await db()).transaction(['notes', 'nbs'], 'readwrite');
    let out;
    try { out = await fn(t.objectStore('notes'), t.objectStore('nbs')); }
    catch (e) { try { t.abort(); } catch { } throw e; }
    await new Promise((res, rej) => { t.oncomplete = res; t.onerror = t.onabort = () => rej(t.error || new Error('이 기기 저장 실패')); });
    return out;
  }

  // ---------- 서버(app/lib/Store.php)와 같은 규칙 ----------
  const hex = n => [...crypto.getRandomValues(new Uint8Array(n))].map(b => b.toString(16).padStart(2, '0')).join('');
  const now = () => Math.floor(Date.now() / 1000);
  const newId = () => { const d = new Date(), p = x => String(x).padStart(2, '0'); return P + d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '-' + hex(4); };
  const cleanTitle = t => [...String(t ?? '').replace(/\r\n|\r|\n|\t/g, ' ').trim()].slice(0, 200).join('');
  const cleanBody = b => String(b ?? '').replace(/\r\n?/g, '\n');
  function cleanTags(tags) {
    if (typeof tags === 'string') tags = tags.split(/[,#]/);
    const out = [];
    for (let t of Array.isArray(tags) ? tags : []) {
      t = [...String(t).replace(/[\r\n,]/g, ' ').trim()].slice(0, 50).join('');
      if (t && !out.includes(t)) out.push(t);
    }
    return out.slice(0, 30);
  }
  function snippet(body, len = 140) {
    let s = String(body || '').replace(/!\[[^\]]*\]\([^)]*\)/g, ' ').replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
      .replace(/^\s*(#{1,6}|[-*+]\s+\[[ xX]\]|[-*+>]|\d+[.)])\s*/gm, '')
      .replace(/<\/?(span|font|u|mark|sub|sup)\b[^>]*>|<br\s*\/?>/gi, '')
      .replace(/\*\*|__|`|~~/g, '');
    s = s.replace(/\s+/g, ' ').trim();
    return [...s].slice(0, len).join('');
  }
  const MAX_BODY = 2 * 1024 * 1024;
  const VIEWS = ['wysiwyg', 'markdown', 'source'];
  /** 목록용 메타 (본문 없이) */
  const meta = n => { const { body, ...m } = n; return m; };
  const NO_FILES = '📱 이 기기 노트에는 첨부(그림·파일)를 넣을 수 없습니다. 첨부가 필요하면 노트를 서버 노트북으로 옮기세요.';

  async function nbList() { return (await all('nbs')).sort((a, b) => a.created - b.created || a.id.localeCompare(b.id)); }
  async function ensureNb() {
    const l = await nbList();
    if (l.length) return l;
    const nb = { id: P + 'nb-' + hex(4), name: '이 기기 노트', created: now() };
    await write((ns, bs) => { bs.put(nb); });
    return [nb];
  }

  // ---------- 동작 (api.php 와 같은 모양으로 돌려줌) ----------
  async function save(inp) {
    if ('body' in inp && new Blob([String(inp.body)]).size > MAX_BODY) throw new Error('노트가 너무 큽니다(2MB 제한)');
    const nbs = await ensureNb();
    const hasNb = id => nbs.some(x => x.id === id);
    return write(async ns => {
      let n, changed = false;
      if (!inp.id) {
        let id;
        do { id = newId(); } while (await req(ns.get(id)));
        const t = now();
        n = { id, title: '', snippet: '', body: '', notebook: hasNb(inp.notebook) ? inp.notebook : nbs[0].id, tags: [],
              created: t, updated: t, rev: 0, trashed: null, pinned: false };
        changed = true;
      } else {
        n = await req(ns.get(inp.id));
        if (!n) throw new Error('노트가 없습니다');
        if ('rev' in inp && inp.rev !== undefined && +inp.rev !== +n.rev) return { ok: false, conflict: true, note: meta(n) };
      }
      if ('title' in inp) { const t = cleanTitle(inp.title); changed = changed || t !== n.title; n.title = t; }
      if ('body' in inp) { const b = cleanBody(inp.body); changed = changed || b !== n.body; n.body = b; }
      if ('notebook' in inp && hasNb(inp.notebook)) n.notebook = inp.notebook;
      if ('tags' in inp) n.tags = cleanTags(inp.tags);
      if ('pinned' in inp) n.pinned = !!inp.pinned;
      if ('fixed' in inp) n.fixed = !!inp.fixed;
      if (changed) { n.snippet = snippet(n.body); if (inp.id) n.updated = now(); }
      n.rev++;
      ns.put(n);
      return { ok: true, note: meta(n) };
    });
  }

  /** 다른 저장 위치에서 옮겨 온 노트 (날짜·태그 그대로) */
  async function importNew(m) {
    const nbs = await ensureNb();
    const t = now(), okT = x => Number.isFinite(+x) && +x > 315532800 && +x < t + 86400;
    const body = cleanBody(m.body);
    if (new Blob([body]).size > MAX_BODY) throw new Error('노트가 너무 큽니다(2MB 제한)');
    return write(async ns => {
      let id;
      do { id = newId(); } while (await req(ns.get(id)));
      const n = { id, title: cleanTitle(m.title), body, snippet: snippet(body),
                  notebook: nbs.some(x => x.id === m.notebook) ? m.notebook : nbs[0].id, tags: cleanTags(m.tags),
                  created: okT(m.created) ? +m.created : t, updated: okT(m.updated) ? +m.updated : t,
                  rev: 1, trashed: null, pinned: !!m.pinned };
      if (m.fixed) n.fixed = true;
      if (VIEWS.includes(m.view)) n.view = m.view;
      ns.put(n);
      return { ok: true, note: meta(n) };
    });
  }

  async function setTrashed(id, tr) {
    return write(async ns => {
      const n = await req(ns.get(id));
      if (!n) throw new Error('노트가 없습니다');
      n.trashed = tr ? now() : null; n.rev++;
      ns.put(n);
      return { ok: true, note: meta(n) };
    });
  }
  async function purge(ids) {
    return write(async ns => {
      let c = 0;
      for (const id of ids) {
        const n = await req(ns.get(id));
        if (n && n.trashed) { ns.delete(id); c++; }
      }
      return c;
    });
  }
  async function search(q, trash) {
    const words = q.toLowerCase().trim().split(/\s+/).filter(Boolean);
    if (!words.length) return [];
    const hits = [];
    for (const n of await all('notes')) {
      if (!!n.trashed !== trash) continue;
      const hay = (n.title + '\n' + n.body + '\n' + n.tags.join(' ')).toLowerCase();
      if (!words.every(w => hay.includes(w))) continue;
      const pos = n.body.toLowerCase().indexOf(words[0]);
      hits.push({ id: n.id, snippet: pos < 0 ? n.snippet : snippet(n.body.slice(Math.max(0, pos - 45), pos + 300)) });
      if (hits.length >= 300) break;
    }
    return hits;
  }

  async function handle(a, x) {
    switch (a) {
      case 'note': {
        const n = await one('notes', x.id);
        if (!n) throw new Error('노트가 없습니다');
        return { ok: true, note: { ...n }, files: [] };
      }
      case 'save': return save(x);
      case 'import': return importNew(x);
      case 'trash': case 'restore': return setTrashed(x.id, a === 'trash');
      case 'note_view':
        return write(async ns => { const n = await req(ns.get(x.id)); if (n && VIEWS.includes(x.view)) { n.view = x.view; ns.put(n); } return { ok: true }; });
      case 'nb_create': {
        const name = cleanTitle(x.name);
        if (!name) throw new Error('노트북 이름을 입력하세요');
        const same = (await nbList()).find(nb => nb.name === name);
        if (same) return { ok: true, notebook: { ...same, remote: 'b' } };
        const nb = { id: P + 'nb-' + hex(4), name, created: now() };
        await write((ns, bs) => { bs.put(nb); });
        return { ok: true, notebook: { ...nb, remote: 'b' } };
      }
      case 'nb_rename': {
        const name = cleanTitle(x.name);
        if (!name) throw new Error('노트북 이름을 입력하세요');
        return write(async (ns, bs) => { const nb = await req(bs.get(x.nb)); if (nb) { nb.name = name; bs.put(nb); } return { ok: true }; });
      }
      case 'nb_delete': {
        const nbs = await nbList();
        if (nbs.length <= 1) throw new Error('노트북은 하나 이상 있어야 합니다');
        const notes = await all('notes');
        if (notes.some(n => n.notebook === x.nb && !n.trashed)) throw new Error('노트북에 노트가 남아 있습니다. 먼저 옮기거나 삭제하세요.');
        const first = nbs.find(nb => nb.id !== x.nb).id;
        return write((ns, bs) => {
          bs.delete(x.nb);
          for (const n of notes) if (n.notebook === x.nb) { n.notebook = first; ns.put(n); }
          return { ok: true };
        });
      }
      case 'upload': case 'file_delete': throw new Error(NO_FILES);
    }
    throw new Error('이 기기 노트에서는 할 수 없는 일입니다');
  }

  /**
   * app.js 의 call() 이 먼저 부른다. 이 기기 몫이면 처리해서 결과를, 아니면 undefined(서버로 보냄).
   * raw(a, opts) = 원래 서버 요청
   */
  async function route(a, opts, raw) {
    const { params = {}, json = {}, form } = opts || {};
    if (a === 'state') {
      const j = await raw(a, opts);
      uid = String((j.user || {}).uid || '');
      dbp = null;
      if (!on() || (j.features && j.features.local)) return j;
      const nbs = await ensureNb();
      j.notebooks = j.notebooks.concat(nbs.map(nb => ({ ...nb, remote: 'b' })));
      j.notes = j.notes.concat((await all('notes')).map(meta));
      // 이 기기 묶음은 서버(🏠) 바로 다음, 원격(☁) 앞
      j.remotes = [{ key: 'b', label: '이 기기', state: 'ok', dev: true }].concat(Array.isArray(j.remotes) ? j.remotes : []);
      return j;
    }
    if (!on()) return undefined;
    const id = String(params.id ?? json.id ?? (form && form.get ? form.get('id') : '') ?? '');
    switch (a) {
      case 'save':
        if (id) {
          if (json.notebook && isDev(id) !== isDev(json.notebook)) throw new Error('다른 저장 위치의 노트북으로는 "노트북 옮기기"로 옮기세요');
          return isDev(id) ? handle(a, json) : undefined;
        }
        return isDev(json.notebook) ? handle(a, json) : undefined;
      case 'note': case 'trash': case 'restore': case 'note_view': case 'upload': case 'file_delete':
        return isDev(id) ? handle(a, { ...json, id }) : undefined;
      case 'nb_create': return json.remote === 'b' ? handle(a, json) : undefined;
      case 'nb_rename': case 'nb_delete': return isDev(json.nb) ? handle(a, json) : undefined;
      case 'purge': {
        const ids = (json.ids || [json.id]).map(String);
        const mine = ids.filter(isDev), rest = ids.filter(i => !isDev(i));
        const c = mine.length ? await purge(mine) : 0;
        const r = rest.length ? await raw(a, { ...opts, json: { ...json, ids: rest } }) : { ok: true, count: 0 };
        return { ...r, count: (r.count || 0) + c };
      }
      case 'empty_trash': {
        const c = await purge((await all('notes')).filter(n => n.trashed).map(n => n.id));
        const r = await raw(a, opts);
        return { ...r, count: (r.count || 0) + c };
      }
      case 'search': {
        const sc = String(params.scope || 'all');
        if (sc !== 'all' && sc !== 'b') return undefined;
        const mine = await search(String(params.q || ''), !!params.trash);
        if (sc === 'b') return { ok: true, hits: mine };
        const r = await raw(a, opts);
        return { ...r, hits: (r.hits || []).concat(mine) };
      }
      case 'move_cross':
        if ((json.ids || []).some(isDev) || isDev(json.notebook)) throw new Error('이 기기 노트는 화면에서 옮깁니다(내부 오류)');
    }
    return undefined;
  }

  /** 켜기: 저장소를 열고 기본 노트북을 만들고, 브라우저가 함부로 지우지 않게(가능하면) 부탁 */
  async function enable() {
    if (!uid) throw new Error('먼저 로그인하세요');
    if (!('indexedDB' in window)) throw new Error('이 브라우저는 기기 저장을 지원하지 않습니다');
    try { localStorage.setItem(flagKey(), '1'); } catch { throw new Error('이 브라우저에서는 기기 저장을 켤 수 없습니다(사생활 보호 모드?)'); }
    await ensureNb();
    let persisted = false;
    try { persisted = !!(navigator.storage && navigator.storage.persist && await navigator.storage.persist()); } catch { }
    return { persisted };
  }
  /** 끄기: 화면에서 숨기기만 (노트는 브라우저에 남아 있어 다시 켜면 보임) */
  function disable() { try { localStorage.removeItem(flagKey()); } catch { } }
  async function count() { try { return (await all('notes')).filter(n => !n.trashed).length; } catch { return 0; } }
  async function usage() {
    try { const e = navigator.storage && navigator.storage.estimate ? await navigator.storage.estimate() : null; return e && e.usage ? e.usage : 0; } catch { return 0; }
  }
  // ---------- 백업 · 복원 (zip, 브라우저 안에서만 — 서버를 거치지 않음) ----------
  // zip 안 구조(서버 백업과 비슷):  device/index.json  {version, kind:'device', time, notebooks:[…], notes:{id: 메타}}
  //                                device/notes/<id>.txt  (첫 줄 제목, 다음 줄부터 본문)
  // zip 안의 id 에는 b~ 를 붙이지 않는다.
  const bakKey = () => 'rgronote.devbak.' + uid;
  const lastBackup = () => { try { return +localStorage.getItem(bakKey()) || 0; } catch { return 0; } };

  const CRC = (() => { const t = new Uint32Array(256); for (let i = 0; i < 256; i++) { let c = i; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[i] = c >>> 0; } return t; })();
  const crc32 = b => { let c = 0xFFFFFFFF; for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 255] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; };
  /** 압축 없이(저장만) zip 만들기. files: [[이름, Uint8Array, 시각(초)]] */
  function zipMake(files) {
    const enc = new TextEncoder(), parts = [], cen = [];
    let off = 0;
    for (const [name, data, ts] of files) {
      const nm = enc.encode(name), crc = crc32(data), d = new Date((ts || now()) * 1000);
      const dt = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
      const tm = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1);
      const h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(6, 0x0800, true);   // UTF-8 이름
      h.setUint16(8, 0, true); h.setUint16(10, tm, true); h.setUint16(12, dt, true);
      h.setUint32(14, crc, true); h.setUint32(18, data.length, true); h.setUint32(22, data.length, true);
      h.setUint16(26, nm.length, true); h.setUint16(28, 0, true);
      parts.push(new Uint8Array(h.buffer), nm, data);
      const c = new DataView(new ArrayBuffer(46));
      c.setUint32(0, 0x02014b50, true); c.setUint16(4, 20, true); c.setUint16(6, 20, true); c.setUint16(8, 0x0800, true);
      c.setUint16(10, 0, true); c.setUint16(12, tm, true); c.setUint16(14, dt, true);
      c.setUint32(16, crc, true); c.setUint32(20, data.length, true); c.setUint32(24, data.length, true);
      c.setUint16(28, nm.length, true); c.setUint32(42, off, true);
      cen.push(new Uint8Array(c.buffer), nm);
      off += 30 + nm.length + data.length;
    }
    const cenSize = cen.reduce((s, x) => s + x.length, 0);
    const e = new DataView(new ArrayBuffer(22));
    e.setUint32(0, 0x06054b50, true); e.setUint16(8, files.length, true); e.setUint16(10, files.length, true);
    e.setUint32(12, cenSize, true); e.setUint32(16, off, true);
    return new Blob([...parts, ...cen, new Uint8Array(e.buffer)], { type: 'application/zip' });
  }
  /** zip 읽기 → Map(이름 → Uint8Array). 저장만(0)·deflate(8) 지원 */
  async function zipRead(buf) {
    const u = new Uint8Array(buf), v = new DataView(buf);
    let e = -1;
    for (let i = u.length - 22; i >= Math.max(0, u.length - 65557); i--) if (v.getUint32(i, true) === 0x06054b50) { e = i; break; }
    if (e < 0) throw new Error('zip 파일이 아닙니다');
    const n = v.getUint16(e + 10, true);
    let p = v.getUint32(e + 16, true);
    const out = new Map(), dec = new TextDecoder();
    for (let k = 0; k < n; k++) {
      if (v.getUint32(p, true) !== 0x02014b50) throw new Error('zip 파일이 깨졌습니다');
      const method = v.getUint16(p + 10, true), csize = v.getUint32(p + 20, true);
      const nl = v.getUint16(p + 28, true), xl = v.getUint16(p + 30, true), cl = v.getUint16(p + 32, true), lo = v.getUint32(p + 42, true);
      const name = dec.decode(u.subarray(p + 46, p + 46 + nl));
      p += 46 + nl + xl + cl;
      if (name.endsWith('/')) continue;
      const ds = lo + 30 + v.getUint16(lo + 26, true) + v.getUint16(lo + 28, true);
      const raw = u.subarray(ds, ds + csize);
      if (method === 0) out.set(name, raw);
      else if (method === 8) {
        if (typeof DecompressionStream === 'undefined') throw new Error('이 브라우저는 압축된 zip 을 풀 수 없습니다');
        out.set(name, new Uint8Array(await new Response(new Blob([raw]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).arrayBuffer()));
      } else throw new Error('지원하지 않는 zip 압축 방식입니다');
    }
    return out;
  }
  const unP = id => (isDev(id) ? id.slice(P.length) : id);

  /** 백업 zip 만들기 → {blob, name, count} */
  async function backup() {
    const nbs = await nbList(), notes = await all('notes'), enc = new TextEncoder();
    const idx = { version: 1, kind: 'device', time: now(), notebooks: nbs.map(nb => ({ ...nb, id: unP(nb.id) })), notes: {} };
    const files = [];
    for (const n of notes) {
      const { body, id, ...m } = n;
      idx.notes[unP(id)] = { ...m, notebook: unP(m.notebook) };
      files.push(['device/notes/' + unP(id) + '.txt', enc.encode(n.title + '\n' + body), n.updated]);
    }
    files.unshift(['device/index.json', enc.encode(JSON.stringify(idx, null, 1)), now()]);
    const d = new Date(), pd = x => String(x).padStart(2, '0');
    try { localStorage.setItem(bakKey(), String(now())); } catch { }
    return { blob: zipMake(files), name: `rgronote-이기기-${d.getFullYear()}${pd(d.getMonth() + 1)}${pd(d.getDate())}-${pd(d.getHours())}${pd(d.getMinutes())}.zip`, count: notes.length };
  }

  /**
   * 백업 zip 을 이 기기에 합치기 (지우는 것 없음). 같은 노트가 있으면 수정 시각이 더 늦은 쪽을 남긴다.
   * → {added, updated, same, notebooks}
   */
  async function restore(file) {
    const z = await zipRead(await file.arrayBuffer());
    const key = [...z.keys()].find(k => /(^|\/)index\.json$/.test(k));
    if (!key) throw new Error('알지로노트 백업 zip 이 아닙니다 (index.json 없음)');
    const root = key.slice(0, -'index.json'.length);
    let idx;
    try { idx = JSON.parse(new TextDecoder().decode(z.get(key))); } catch { throw new Error('백업의 index.json 을 읽을 수 없습니다'); }
    if (idx.kind !== 'device') throw new Error('이 기기 백업이 아닙니다.\n서버 백업 zip 은 왼쪽 아래 "백업·복원" 에서 복원하세요.');
    const ok = id => /^[\w-]{1,64}$/.test(String(id));
    const cur = await ensureNb();
    const nbIds = new Set(cur.map(x => x.id));
    const newNbs = (Array.isArray(idx.notebooks) ? idx.notebooks : []).filter(nb => ok(nb.id) && !nbIds.has(P + nb.id))
      .map(nb => ({ id: P + nb.id, name: cleanTitle(nb.name) || '가져온 노트북', created: +nb.created || now() }));
    newNbs.forEach(nb => nbIds.add(nb.id));
    const fallback = (cur[0] || newNbs[0] || {}).id;
    const r = { added: 0, updated: 0, same: 0, notebooks: newNbs.length };
    const dec = new TextDecoder();
    const items = [];
    for (const [id, m] of Object.entries(idx.notes || {})) {
      if (!ok(id)) continue;
      const raw = z.get(root + 'notes/' + id + '.txt');
      if (!raw) continue;
      const txt = cleanBody(dec.decode(raw).replace(/^﻿/, '')), nl = txt.indexOf('\n');
      const title = cleanTitle(nl < 0 ? txt : txt.slice(0, nl)), body = nl < 0 ? '' : txt.slice(nl + 1);
      const t = now(), okT = x => Number.isFinite(+x) && +x > 315532800 && +x < t + 86400;
      const nb = nbIds.has(P + m.notebook) ? P + m.notebook : fallback;
      const n = { id: P + id, title, body, snippet: snippet(body), notebook: nb, tags: cleanTags(m.tags),
                  created: okT(m.created) ? +m.created : t, updated: okT(m.updated) ? +m.updated : t,
                  rev: Math.max(1, +m.rev || 1), trashed: okT(m.trashed) ? +m.trashed : null, pinned: !!m.pinned };
      if (m.fixed) n.fixed = true;
      if (VIEWS.includes(m.view)) n.view = m.view;
      items.push(n);
    }
    if (!items.length && !newNbs.length) throw new Error('백업에 노트가 없습니다');
    await write(async (ns, bs) => {
      newNbs.forEach(nb => bs.put(nb));
      for (const n of items) {
        const old = await req(ns.get(n.id));
        if (!old) { ns.put(n); r.added++; continue; }
        if (old.title === n.title && old.body === n.body) { r.same++; continue; }
        if (n.updated > old.updated) { n.rev = old.rev + 1; ns.put(n); r.updated++; } else r.same++;
      }
    });
    return r;
  }

  return { isDev, on, route, enable, disable, count, usage, NO_FILES, importNote: m => importNew(m), backup, restore, lastBackup };
})();
