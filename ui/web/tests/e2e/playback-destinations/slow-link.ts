import { createServer, connect, type AddressInfo, type Socket } from 'node:net'

export interface SlowLink {
  /** For the `proxy` of a browser context. */
  proxy: { server: string; bypass: string }
  /** Milliseconds that everything needs from now on, each way. */
  delay: number
  close(): void
}

/** A tunnel to the server under test that passes everything on late. DevTools do not slow a WebSocket down. */
export async function openSlowLink(): Promise<SlowLink> {
  const sockets = new Set<Socket>()
  const pass = (from: Socket, to: Socket) => {
    from.on('data', data => { setTimeout(() => { if (!to.destroyed) to.write(data) }, link.delay) })
    from.on('close', () => { setTimeout(() => { to.destroy() }, link.delay) })
    from.on('error', () => { to.destroy() })
  }
  const server = createServer(client => {
    sockets.add(client)
    client.on('error', () => { client.destroy() })
    client.once('data', head => {
      const [, host, port] = /^CONNECT ([^:]+):(\d+)/.exec(head.toString()) ?? []
      if (!host) return client.destroy()
      const upstream = connect(Number(port), host, () => {
        client.write('HTTP/1.1 200 OK\r\n\r\n')
        pass(client, upstream)
      })
      sockets.add(upstream)
      pass(upstream, client)
    })
  })
  await new Promise<void>(resolve => { server.listen(0, '127.0.0.1', resolve) })
  const link: SlowLink = {
    // Chromium leaves a proxy out for the addresses of this machine unless it is told otherwise.
    proxy: { server: `http://127.0.0.1:${(server.address() as AddressInfo).port}`, bypass: '<-loopback>' },
    delay: 0,
    close: () => { sockets.forEach(socket => socket.destroy()); server.close() },
  }
  return link
}
