// Runs in the page of the engine, whose frames never get it.
if (window.baanderBook) {
    new QWebChannel(qt.webChannelTransport, ({ objects: { app } }) => {
        app.command.connect(command => window.baanderBook.send(command));
        window.baanderBook.connect({ postMessage: event => app.tell(event) });
    });
}
