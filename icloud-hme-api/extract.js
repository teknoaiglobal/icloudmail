
const fs = require('fs');
const c = fs.readFileSync('../code.txt', 'utf-8');
const d = (c.match(/dsid=(\d+)/)||[])[1];
const i = (c.match(/clientId=([a-f0-9\-]+)/)||[])[1];
const s = (c.match(/https:\/\/([a-zA-Z0-9.-]+)\/v1\/hme/)||[])[1];
const ck = (c.match(/-b\s+'([^']+)'/)||[])[1];
const env = 'PORT=3000\nFRONTEND_URL=*\nICLOUD_SUBDOMAIN=' + s + '\nDSID=' + d + '\nCLIENT_ID=' + i + '\nICLOUD_COOKIES=' + ck + '\n';
fs.writeFileSync('.env', env);
console.log('ENV generated successfully');

