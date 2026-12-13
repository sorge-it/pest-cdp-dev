// A service worker that fetches the URL of each message itself and posts back the text of the
// answer, or the message of its failure.
self.addEventListener('message', (event) => {
    event.waitUntil(fetch(event.data)
        .then((response) => response.text(), (error) => error.message)
        .then((text) => event.source.postMessage(text)));
});
