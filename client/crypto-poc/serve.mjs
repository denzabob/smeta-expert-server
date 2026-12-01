import { createHash } from 'node:crypto'
import { readFile } from 'node:fs/promises'
import { createServer } from 'node:http'
import { fileURLToPath } from 'node:url'
import { build } from 'vite'

const host = '127.0.0.1'
const port = 4178
const origin = `http://${host}:${port}`
const expectedSdkHash = 'd54cfe9186c4b6dbe9ed73d83f289d31da7b50000b48ba3e7c278e820578086b'
const [sdkFile] = process.argv.slice(2)
if (!sdkFile) {
  process.exitCode = 1
  throw new Error('Укажите путь к официальному cadesplugin_api.js 2.4.5.')
}

const sdkBytes = await readFile(sdkFile)
if (createHash('sha256').update(sdkBytes).digest('hex') !== expectedSdkHash) {
  throw new Error('SHA-256 файла SDK не совпадает с закреплённой версией 2.4.5.')
}

const bundle = await build({
  configFile: false,
  root: fileURLToPath(new URL('.', import.meta.url)),
  publicDir: false,
  build: {
    write: false,
    sourcemap: false,
    target: 'chrome130',
    modulePreload: false,
    // Шрифты отдаются файлами: CSP не разрешает data: URI.
    assetsInlineLimit: 0,
  },
})
const assets = new Map([
  ['/sdk/cadesplugin_api.js', { body: sdkBytes, type: 'text/javascript; charset=utf-8' }],
])
for (const part of Array.isArray(bundle) ? bundle : [bundle]) {
  for (const file of part.output) {
    const body = file.type === 'asset' ? file.source : file.code
    const type = file.fileName.endsWith('.html')
      ? 'text/html; charset=utf-8'
      : file.fileName.endsWith('.css')
        ? 'text/css; charset=utf-8'
        : file.fileName.endsWith('.woff2')
          ? 'font/woff2'
          : 'text/javascript; charset=utf-8'
    assets.set('/' + file.fileName, { body, type })
  }
}

const headers = {
  'Cache-Control': 'no-store',
  'Content-Security-Policy': [
    "default-src 'none'",
    "script-src 'self' chrome-extension://iifchhfnnmpdbibifmlinfihpiffoq/nmcades_plugin_api.js chrome-extension://pfhgbfnnjiafkhfdkmpiflachepdcjod/nmcades_plugin_api.js",
    "style-src 'self'",
    "font-src 'self'",
    "connect-src 'none'",
    "base-uri 'none'",
    "form-action 'none'",
    "frame-ancestors 'none'",
    "object-src 'none'",
  ].join('; '),
  'Referrer-Policy': 'no-referrer',
  'X-Content-Type-Options': 'nosniff',
  'X-Robots-Tag': 'noindex, nofollow',
}

createServer((request, response) => {
  if (request.headers.host !== `${host}:${port}`) {
    response.writeHead(421, headers).end()
    return
  }
  if (request.method !== 'GET' && request.method !== 'HEAD') {
    response.writeHead(405, { ...headers, Allow: 'GET, HEAD' }).end()
    return
  }
  if (request.url === '/favicon.ico') {
    response.writeHead(204, headers).end()
    return
  }
  const asset = assets.get(request.url === '/' ? '/index.html' : request.url)
  if (!asset) {
    response.writeHead(404, headers).end()
    return
  }
  response
    .writeHead(200, { ...headers, 'Content-Type': asset.type })
    .end(request.method === 'HEAD' ? undefined : asset.body)
}).listen(port, host, () => {
  process.stdout.write(`Призма Крипто · локальный прототип — ${origin}\n`)
})
