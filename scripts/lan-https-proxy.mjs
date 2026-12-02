import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';

const [certificatePath, keyPath, host = '0.0.0.0', port = '8443'] = process.argv.slice(2);

if (!certificatePath || !keyPath) {
    console.error('Usage: node scripts/lan-https-proxy.mjs <certificate.pem> <key.pem> [host] [port]');
    process.exit(1);
}

const server = https.createServer({
    cert: fs.readFileSync(certificatePath),
    key: fs.readFileSync(keyPath),
}, (request, response) => {
    const headers = {
        ...request.headers,
        host: '127.0.0.1:8000',
        'x-forwarded-host': request.headers.host,
        'x-forwarded-proto': 'https',
    };
    const upstream = http.request({
        hostname: '127.0.0.1',
        port: 8000,
        path: request.url,
        method: request.method,
        headers,
    }, (upstreamResponse) => {
        response.writeHead(upstreamResponse.statusCode ?? 502, upstreamResponse.headers);
        upstreamResponse.pipe(response);
    });

    upstream.on('error', () => {
        if (!response.headersSent) response.writeHead(502, { 'content-type': 'text/plain; charset=utf-8' });
        response.end('Laravel belum berjalan pada 127.0.0.1:8000.');
    });
    request.pipe(upstream);
});

server.listen(Number(port), host, () => {
    console.log(`HTTPS LAN aktif pada https://${host}:${port}`);
    console.log('Tekan Ctrl+C untuk menghentikan proxy.');
});
