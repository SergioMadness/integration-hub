import '../css/landing.css';

const demo = document.getElementById('demo');
const play = document.getElementById('demo-play');
const status = document.getElementById('demo-status');

const stages = [
    ['site', 'Форма передала заявку'],
    ['crm', 'В CRM создан лид'],
    ['message', 'Менеджер получил сообщение'],
];

play.hidden = false;
status.textContent = 'Готов к запуску';
play.addEventListener('click', async () => {
    if (play.getAttribute('aria-disabled') === 'true') return;

    play.setAttribute('aria-disabled', 'true');
    const label = play.querySelector('span');
    label.textContent = 'Выполняется';
    for (const [stage, message] of stages) {
        demo.dataset.stage = stage;
        status.textContent = message;
        await new Promise(resolve => window.setTimeout(resolve, 1200));
    }
    demo.dataset.stage = 'complete';
    status.textContent = 'Все шаги выполнены';
    label.textContent = 'Повторить пример';
    play.removeAttribute('aria-disabled');
});
