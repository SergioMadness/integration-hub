import Alpine from 'alpinejs';
import { initDashboard } from './dashboard.js';
import { propertiesPanel } from './flow-editor/panel.js';

window.Alpine = Alpine;
Alpine.data('propertiesPanel', propertiesPanel);
Alpine.start();
initDashboard();
