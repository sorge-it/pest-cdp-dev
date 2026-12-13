// A dedicated worker that fetches the URL of each message and posts back the text of the answer,
// or the message of its failure. With `nested`, a worker of its own fetches the URL, then ends.
onmessage = (event) => {
    if (event.data.nested) {
        const nested = new Worker('/dedicated.js');
        nested.onmessage = (answer) => {
            nested.terminate();
            postMessage(answer.data);
        };
        nested.postMessage(event.data.nested);

        return;
    }

    fetch(event.data)
        .then((response) => response.text(), (error) => error.message)
        .then((text) => postMessage(text));
};
