/* Factures FLP — Face ID / Touch ID (clés d'accès). Utilisé par l'écran de connexion et les Réglages. */
(function () {
  const B = (window.FLP && FLP.base) || (document.querySelector('meta[name=flp-base]') || {}).content || '/factures/';
  const URL_ = B + 'faceid.php?a=';
  const enc = buf => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const dec = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), c => c.charCodeAt(0));
  async function post(a, data, token) {
    const fd = new FormData(); for (const k in (data || {})) fd.append(k, data[k]);
    const r = await fetch(URL_ + a, { method: 'POST', body: fd, credentials: 'same-origin', headers: token ? { 'X-FLP': token } : {} });
    let j = {}; try { j = await r.json(); } catch (e) {}
    if (!r.ok || !j.ok) { const e = new Error(j.msg || 'Erreur ' + r.status); e.status = r.status; throw e; }
    return j;
  }
  const why = e => e && e.name === 'NotAllowedError' ? 'Face ID annulé.' : e && e.name === 'InvalidStateError' ? 'Face ID est déjà activé sur cet appareil.' : (e && e.message) || 'Face ID indisponible.';

  const FID = {
    /* Cet appareil a-t-il Face ID / Touch ID utilisable par le site ? */
    async available() {
      try { return !!(window.PublicKeyCredential && await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()); } catch (e) { return false; }
    },
    /* Activer sur cet appareil (déjà connecté) */
    async register(token, nom) {
      const { o } = await post('reg_opts', {}, token);
      o.challenge = dec(o.challenge); o.user.id = dec(o.user.id);
      o.excludeCredentials = (o.excludeCredentials || []).map(c => ({ ...c, id: dec(c.id) }));
      let cr;
      try { cr = await navigator.credentials.create({ publicKey: o }); }
      catch (e) { const er = new Error(why(e)); er.name = e.name; throw er; }
      const j = await post('reg', { cd: enc(cr.response.clientDataJSON), att: enc(cr.response.attestationObject), nom: nom || '' }, token);
      try { localStorage.setItem('flp-fid', 'on'); } catch (e) {}
      return j;
    },
    /* Déverrouiller : renvoie l'adresse où aller */
    async unlock(next) {
      const { o } = await post('auth_opts', {});
      o.challenge = dec(o.challenge);
      o.allowCredentials = (o.allowCredentials || []).map(c => ({ ...c, id: dec(c.id) }));
      let a;
      try { a = await navigator.credentials.get({ publicKey: o }); }
      catch (e) { const er = new Error(why(e)); er.name = e.name; throw er; }
      const j = await post('auth', { id: enc(a.rawId), cd: enc(a.response.clientDataJSON), ad: enc(a.response.authenticatorData), sig: enc(a.response.signature), next: next || '' });
      try { localStorage.setItem('flp-fid', 'on'); } catch (e) {}
      return j.go;
    },
    async list() { const r = await fetch(URL_ + 'appareils', { credentials: 'same-origin' }); const j = await r.json(); return j.creds || []; },
    del: (token, id) => post('del', { id }, token),
    deviceName() {
      const u = navigator.userAgent;
      return /iPhone/.test(u) ? 'iPhone' : /iPad/.test(u) || (/Macintosh/.test(u) && navigator.maxTouchPoints > 1) ? 'iPad' : /Mac/.test(u) ? 'Mac' : /Android/.test(u) ? 'Android' : 'Cet appareil';
    },
  };
  window.FLPFace = FID;
})();
