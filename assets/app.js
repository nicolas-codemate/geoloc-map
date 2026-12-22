import './stimulus_bootstrap.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
import './styles/app.css';
import LiveController from '@symfony/ux-live-component';
import { installMapRefreshBackend } from './map/map_refresh_backend.js';

installMapRefreshBackend(LiveController);
