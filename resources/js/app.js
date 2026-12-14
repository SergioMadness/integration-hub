import Alpine from 'alpinejs';
import { initDashboard } from './dashboard.js';
import { propertiesPanel } from './flow-editor/panel.js';
import { scheduleLabel, workflowSchedule } from './flow-editor/schedule.js';

import { operatorConversation } from './operatorConversation.js';

window.Alpine = Alpine;
Alpine.data('operatorConversation', operatorConversation);
Alpine.data('propertiesPanel', propertiesPanel);
Alpine.data('workflowSchedule', workflowSchedule);
document.querySelectorAll('[data-schedule-label]').forEach(element => {
    element.textContent = scheduleLabel(element.textContent);
});
Alpine.start();
initDashboard();
