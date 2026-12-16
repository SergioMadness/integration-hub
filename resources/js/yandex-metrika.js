const counterId = Number(document.querySelector('script[data-yandex-metrika-id]').dataset.yandexMetrikaId);

if (!window.ym) {
    window.ym = function () {
        (window.ym.a ??= []).push(arguments);
    };
    window.ym.l = Date.now();

    const script = document.createElement('script');
    script.async = true;
    script.src = `https://mc.yandex.ru/metrika/tag.js?id=${counterId}`;
    document.head.append(script);
}

window.ym(counterId, 'init', { webvisor: false });
