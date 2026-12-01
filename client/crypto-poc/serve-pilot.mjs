import { createHash } from 'node:crypto'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { createServer } from 'vite'

const [sdkFile, apiPort = '8000'] = process.argv.slice(2)
if (!sdkFile || !/^\d{1,5}$/.test(apiPort) || Number(apiPort) < 1 || Number(apiPort) > 65535) {
  throw new Error('Укажите путь к официальному cadesplugin_api.js и порт локального API.')
}

const sdkBytes = await readFile(sdkFile)
const sdkHash = 'd54cfe9186c4b6dbe9ed73d83f289d31da7b50000b48ba3e7c278e820578086b'
if (createHash('sha256').update(sdkBytes).digest('hex') !== sdkHash) {
  throw new Error('SHA-256 файла SDK не совпадает с закреплённой версией 2.4.5.')
}

const host = '127.0.0.1'
const port = 5176
const api = `http://${host}:${apiPort}`
const proxy = { target: api, changeOrigin: true }
process.env.VITE_CRYPTO_PILOT_ENABLED = 'true'

const server = await createServer({
  root: fileURLToPath(new URL('../', import.meta.url)),
  server: { host, port, strictPort: true, proxy: { '^/api': proxy, '^/sanctum': proxy } },
  plugins: [{
    name: 'prism-crypto-local-sdk',
    configureServer(vite) {
      vite.middlewares.use((request, response, next) => {
        if (request.headers.host !== `${host}:${port}`) {
          response.writeHead(421).end()
          return
        }
        if (request.url !== '/crypto-sdk/cadesplugin_api.js') {
          next()
          return
        }
        if (request.method !== 'GET' && request.method !== 'HEAD') {
          response.writeHead(405, { Allow: 'GET, HEAD' }).end()
          return
        }
        response.writeHead(200, {
          'Cache-Control': 'no-store',
          'Content-Type': 'text/javascript; charset=utf-8',
          'X-Content-Type-Options': 'nosniff',
        }).end(request.method === 'HEAD' ? undefined : sdkBytes)
      })
    },
  }],
})

await server.listen()
server.printUrls()
