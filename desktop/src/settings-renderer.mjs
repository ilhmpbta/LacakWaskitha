const url = document.querySelector('#url');
const key = document.querySelector('#key');
const model = document.querySelector('#model');
const status = document.querySelector('#status');
const saveButton = document.querySelector('#save');

function showStatus(message) {
    status.textContent = message;
}

// Bridgeless renderers are the only way an old installer can end up here;
// without the preload every IPC call below would fail with a blank status.
if (!window.lacakwaskithaSettings) {
    showStatus(
        'This dialog cannot save settings: the installed build has no settings bridge. Install the latest build, then add the credentials manually to .env in the LacakWaskitha data folder.',
    );
} else {
    wire();
}

function wire() {
    const bridge = window.lacakwaskithaSettings;

    async function load() {
        const settings = await bridge.load();

        url.value = settings.openaiUrl ?? '';
        key.value = settings.openaiApiKey ?? '';
        model.value = settings.openaiModel ?? '';
    }

    saveButton.addEventListener('click', async () => {
        saveButton.disabled = true;

        try {
            await bridge.save({
                openaiUrl: url.value.trim(),
                openaiApiKey: key.value.trim(),
                openaiModel: model.value.trim(),
            });

            showStatus('Saved. Restart LacakWaskitha to apply.');
            setTimeout(() => bridge.close(), 800);
        } catch (error) {
            showStatus(
                `Could not save: ${error.message}. The settings live in .env inside the LacakWaskitha data folder.`,
            );
        } finally {
            saveButton.disabled = false;
        }
    });

    document
        .querySelector('#cancel')
        .addEventListener('click', () => bridge.close());

    load().catch((error) =>
        showStatus(`Could not read settings: ${error.message}`),
    );
}
