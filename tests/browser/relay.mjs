// Stands between the browser and the application, to do what a bad connection does.
import http from 'node:http';
import { BASE } from './setup.mjs';

/** Starts one; `answer(req, body, res)` may take over what goes back to the browser,
 *  by returning true. The application has done its part by then. */
export async function relay(answer) {
  const app = new URL(BASE);
  const server = http.createServer((req, res) => {
    const ask = http.request({ host: app.hostname, port: app.port || 80, path: req.url, method: req.method, headers: req.headers }, async (got) => {
      const pieces = [];
      for await (const piece of got) pieces.push(piece);
      const body = Buffer.concat(pieces);
      const headers = Object.fromEntries(Object.entries(got.headers).filter(([name]) => !['transfer-encoding', 'connection'].includes(name)));
      if (await answer(req, { status: got.statusCode, headers, body }, res)) return;
      res.writeHead(got.statusCode, headers).end(body);
    });
    ask.on('error', () => res.destroy());
    req.pipe(ask);
  });
  await new Promise((done) => server.listen(0, '127.0.0.1', done));
  const base = `http://127.0.0.1:${server.address().port}`;
  return {
    through: (link) => link.replace(new URL(link).origin, base),
    close: () => { server.closeAllConnections(); server.close(); },
  };
}
