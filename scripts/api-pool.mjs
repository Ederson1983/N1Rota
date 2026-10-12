#!/usr/bin/env node
/**
 * Servidor de desenvolvimento concorrente da API do N1Rota.
 *
 * `php -S` atende uma conexão por vez e PHP_CLI_SERVER_WORKERS não funciona
 * no Windows. Este script sobe N processos `php -S` independentes, cada um em
 * uma porta interna, e um balanceador HTTP que despacha cada requisição a um
 * worker livre (os demais aguardam em fila). Sem dependências externas.
 *
 * Uso: node scripts/api-pool.mjs [--port 8000] [--workers 4] [--base-port 8100]
 * Variáveis de ambiente são repassadas aos workers (ex.: DB_DATABASE no E2E).
 */
import { spawn } from 'node:child_process'
import http from 'node:http'
import net from 'node:net'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const backend = path.join(root, 'backend')
const router = path.join(
  backend,
  'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
)

function option(name, fallback) {
  const index = process.argv.indexOf(`--${name}`)
  return index > -1 ? Number(process.argv[index + 1]) : fallback
}

const port = option('port', 8000)
const size = option('workers', 4)
const basePort = option('base-port', 8100)
const host = '127.0.0.1'

const env = {
  ...process.env,
  PHP_INI_SCAN_DIR: process.env.PHP_INI_SCAN_DIR ?? path.join(root, 'infra', 'php'),
}
delete env.PHP_CLI_SERVER_WORKERS

const workers = Array.from({ length: size }, (_, index) => ({
  port: basePort + index,
  busy: false,
  process: null,
}))
const queue = []
let stopping = false

function startWorker(worker) {
  worker.process = spawn('php', ['-S', `${host}:${worker.port}`, router], {
    cwd: path.join(backend, 'public'),
    env,
    stdio: ['ignore', 'ignore', 'pipe'],
    windowsHide: true,
  })
  // O servidor embutido registra cada acesso no stderr; só erros interessam.
  worker.process.stderr.on('data', (chunk) => {
    for (const line of String(chunk).split(/\r?\n/)) {
      if (/(PHP (Fatal|Parse|Warning)|Failed to listen)/.test(line))
        console.error(`[php:${worker.port}] ${line}`)
    }
  })
  worker.process.on('exit', (code) => {
    if (stopping) return
    console.error(`[api-pool] worker ${worker.port} saiu (código ${code}); reiniciando.`)
    worker.busy = false
    setTimeout(() => startWorker(worker), 500)
  })
}

function waitForPort(target, timeoutMs = 15000) {
  const deadline = Date.now() + timeoutMs
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const socket = net.connect(target, host)
      socket.once('connect', () => {
        socket.destroy()
        resolve()
      })
      socket.once('error', () => {
        socket.destroy()
        if (Date.now() > deadline) reject(new Error(`worker ${target} não respondeu`))
        else setTimeout(attempt, 100)
      })
    }
    attempt()
  })
}

function acquire() {
  const free = workers.find((worker) => !worker.busy)
  if (free) {
    free.busy = true
    return Promise.resolve(free)
  }
  return new Promise((resolve) => queue.push(resolve))
}

function release(worker) {
  const next = queue.shift()
  if (next) next(worker)
  else worker.busy = false
}

const server = http.createServer(async (request, response) => {
  const worker = await acquire()
  let released = false
  const done = () => {
    if (!released) {
      released = true
      release(worker)
    }
  }

  const upstream = http.request(
    {
      host,
      port: worker.port,
      method: request.method,
      path: request.url,
      headers: { ...request.headers, connection: 'close' },
      agent: false,
    },
    (upstreamResponse) => {
      response.writeHead(upstreamResponse.statusCode ?? 502, upstreamResponse.headers)
      upstreamResponse.pipe(response)
      upstreamResponse.on('end', done)
      upstreamResponse.on('error', done)
    },
  )

  upstream.on('error', (error) => {
    done()
    if (!response.headersSent) response.writeHead(502, { 'content-type': 'text/plain' })
    response.end(`api-pool: ${error.message}`)
  })
  response.on('close', () => {
    if (!response.writableFinished) upstream.destroy()
    done()
  })
  request.pipe(upstream)
})

function stop() {
  stopping = true
  for (const worker of workers) worker.process?.kill()
  server.close()
  process.exit(0)
}

process.on('SIGINT', stop)
process.on('SIGTERM', stop)
process.on('exit', () => {
  for (const worker of workers) worker.process?.kill()
})

/** A primeira requisição de cada worker compila o framework (OPcache é por processo). */
async function warmUp(worker) {
  for (const route of ['/up', '/api/v1/me', '/sanctum/csrf-cookie']) {
    await new Promise((resolve) => {
      const request = http.get(
        {
          host,
          port: worker.port,
          path: route,
          agent: false,
          headers: { accept: 'application/json' },
        },
        (response) => {
          response.resume()
          response.on('end', resolve)
        },
      )
      request.on('error', resolve)
    })
  }
}

workers.forEach(startWorker)
await Promise.all(workers.map((worker) => waitForPort(worker.port).then(() => warmUp(worker))))
server.listen(port, host, () => {
  console.log(
    `[api-pool] http://${host}:${port} com ${size} workers PHP (${basePort}-${basePort + size - 1})`,
  )
})
