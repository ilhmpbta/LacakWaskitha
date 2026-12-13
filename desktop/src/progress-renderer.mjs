const step = document.getElementById('step');

window.lacakwaskithaProgress?.onStep((text) => {
    if (typeof text === 'string' && text.trim() !== '') {
        step.textContent = text;
    }
});
