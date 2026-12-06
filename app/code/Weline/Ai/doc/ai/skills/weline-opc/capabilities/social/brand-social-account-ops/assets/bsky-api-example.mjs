import fs from 'node:fs';

const PDS = 'https://fibercap.us-west.host.bsky.network';
const DID = 'did:plc:y4w3lw5sa336327sdngkzdmg';
const HANDLE = 'changanhanfu.bsky.social';
const ACCESS = process.env.BSKY_ACCESS;
const BANNER = '/Users/weline/Project/Official/框架/websites/changanhanfu.com/assets-brand-social/changanhanfu-banner-x-1500x500.png';

const H = { Authorization: `Bearer ${ACCESS}` };
const log = (...a) => console.log(...a);

// 1) current profile record
const getUrl = `${PDS}/xrpc/com.atproto.repo.getRecord?repo=${encodeURIComponent(DID)}&collection=app.bsky.actor.profile&rkey=self`;
const g = await fetch(getUrl, { headers: H });
const gj = await g.json();
log('GET record status:', g.status);
log('GET record cid:', gj.cid);
log('GET value:', JSON.stringify(gj.value, null, 2).slice(0, 900));

const value = gj.value || { $type: 'app.bsky.actor.profile' };

// 2) upload banner blob
const bytes = fs.readFileSync(BANNER);
log('banner bytes:', bytes.length);
const u = await fetch(`${PDS}/xrpc/com.atproto.repo.uploadBlob`, {
  method: 'POST',
  headers: { ...H, 'Content-Type': 'image/png' },
  body: bytes,
});
const uj = await u.json();
log('UPLOAD status:', u.status, JSON.stringify(uj).slice(0, 400));
if (!uj.blob) { log('NO_BLOB — aborting'); process.exit(1); }

// 3) putRecord with banner
const record = { ...value, $type: 'app.bsky.actor.profile', banner: uj.blob };
delete record.$type;
const body = {
  repo: DID,
  collection: 'app.bsky.actor.profile',
  rkey: 'self',
  record: { ...record, $type: 'app.bsky.actor.profile' },
};
if (gj.cid) body.swapRecord = gj.cid;

const p = await fetch(`${PDS}/xrpc/com.atproto.repo.putRecord`, {
  method: 'POST',
  headers: { ...H, 'Content-Type': 'application/json' },
  body: JSON.stringify(body),
});
const pj = await p.json();
log('PUT status:', p.status, JSON.stringify(pj).slice(0, 500));

// 4) verify via public API
const v = await fetch(`https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile?actor=${HANDLE}`);
const vj = await v.json();
log('VERIFY:', JSON.stringify({
  handle: vj.handle,
  displayName: vj.displayName,
  description: (vj.description || '').slice(0, 80),
  avatar: vj.avatar,
  banner: vj.banner,
}, null, 2));
