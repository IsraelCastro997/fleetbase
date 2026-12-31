'use strict';

const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { spawnSync } = require('node:child_process');

const consoleDir = path.resolve(__dirname, '..');
const distDir = path.join(consoleDir, 'dist');
const publicDir = path.join(consoleDir, 'public');
const polyfillPath = path.join(__dirname, 'node24-util-polyfill.cjs');

const apiHost = (process.env.API_HOST || 'https://apimandaditos.expertos-en-convenciones.com').replace(/\/+$/, '');

console.log(`[build:prod] Compilando Console para produccion (API_HOST=${apiHost})...`);

const env = {
    ...process.env,
    API_HOST: apiHost,
    API_SECURE: process.env.API_SECURE || 'true',
    NODE_OPTIONS: [process.env.NODE_OPTIONS, `--require=${polyfillPath}`].filter(Boolean).join(' '),
};

const emberBin = path.join(consoleDir, 'node_modules', 'ember-cli', 'bin', 'ember');
const result = spawnSync(process.execPath, [emberBin, 'build', '--environment=production'], {
    cwd: consoleDir,
    env,
    stdio: 'inherit',
});

if (result.status !== 0) {
    process.exit(result.status || 1);
}

// 1. Escribir fleetbase.config.json de produccion
fs.writeFileSync(
    path.join(distDir, 'fleetbase.config.json'),
    JSON.stringify({ API_HOST: apiHost }, null, 4) + '\n',
    'utf8'
);

// 2. Asegurar .htaccess para SPA en Hostinger
const htaccessPath = path.join(distDir, '.htaccess');
if (!fs.existsSync(htaccessPath)) {
    fs.writeFileSync(
        htaccessPath,
        [
            'RewriteEngine On',
            'RewriteCond %{HTTPS} off',
            'RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]',
            '',
            'RewriteCond %{REQUEST_FILENAME} !-f',
            'RewriteCond %{REQUEST_FILENAME} !-d',
            'RewriteRule ^ index.html [L]',
            '',
        ].join('\n'),
        'utf8'
    );
}

// 3. Copiar assets sin fingerprint requeridos por paginas estaticas de Mandaditos
const unFingerprinted = [
    'js/whatsapp-inbox-service.js',
    'images/mandaditos-moto-online.svg',
    'images/mandaditos-moto-offline.svg',
];
for (const rel of unFingerprinted) {
    const src = path.join(publicDir, rel);
    const dst = path.join(distDir, rel);
    if (fs.existsSync(src)) {
        fs.mkdirSync(path.dirname(dst), { recursive: true });
        fs.copyFileSync(src, dst);
    }
}

// 4. Reemplazar ~registry/ por registry/ (Hostinger bloquea URLs con ~ con 403) y actualizar SRI en index.html
function walkJs(dir, out = []) {
    if (!fs.existsSync(dir)) return out;
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) walkJs(full, out);
        else if (entry.name.endsWith('.js')) out.push(full);
    }
    return out;
}

const patchedFiles = new Map();
for (const jsFile of walkJs(distDir)) {
    const content = fs.readFileSync(jsFile, 'utf8');
    if (content.includes('~registry/')) {
        const updated = content.replace(/~registry\//g, 'registry/');
        const buf = Buffer.from(updated, 'utf8');
        fs.writeFileSync(jsFile, buf);
        const s256 = crypto.createHash('sha256').update(buf).digest('base64');
        const s512 = crypto.createHash('sha512').update(buf).digest('base64');
        const webPath = '/' + path.relative(distDir, jsFile).replace(/\\/g, '/');
        patchedFiles.set(webPath, `sha256-${s256} sha512-${s512}`);
    }
}

const indexPath = path.join(distDir, 'index.html');
if (patchedFiles.size > 0 && fs.existsSync(indexPath)) {
    let html = fs.readFileSync(indexPath, 'utf8');
    for (const [webPath, integrity] of patchedFiles.entries()) {
        const escaped = webPath.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        html = html.replace(
            new RegExp(`(src="${escaped}"[^>]*integrity=")[^"]*(")`),
            `$1${integrity}$2`
        );
    }
    fs.writeFileSync(indexPath, html, 'utf8');
}

console.log(`[build:prod] Listo. dist/ configurado para ${apiHost} (${patchedFiles.size} JS ajustados para Hostinger).`);
