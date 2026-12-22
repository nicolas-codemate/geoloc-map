import '@hotwired/turbo';
import { Application } from '@hotwired/stimulus';
import './styles/admin.css';
import { loadControllersWhenUsed } from './admin/controller_loader.js';

loadControllersWhenUsed(Application.start(), {
    'confirmation-dialog': () => import('./admin/confirmation_dialog_controller.js'),
    'copy-text': () => import('./admin/copy_text_controller.js'),
    'embed-code-size': () => import('./admin/embed_code_size_controller.js'),
    'flash-message': () => import('./admin/flash_message_controller.js'),
    'form-error-summary': () => import('./admin/form_error_summary_controller.js'),
    'form-submission-feedback': () => import('./admin/form_submission_feedback_controller.js'),
    'geolocated-object-editor': () => import('./admin/geolocated_object_editor_controller.js'),
    'geolocation-source-tester': () => import('./admin/geolocation_source_tester_controller.js'),
    'map-center-picker': () => import('./admin/map_center_picker_controller.js'),
    'map-rename-confirmation': () => import('./admin/map_rename_confirmation_controller.js'),
    'password-visibility-toggle': () => import('./admin/password_visibility_toggle_controller.js'),
    'repeated-submission': () => import('./admin/repeated_submission_controller.js'),
    'save-shortcut': () => import('./admin/save_shortcut_controller.js'),
    'source-states': () => import('./admin/source_states_controller.js'),
    'text-download': () => import('./admin/text_download_controller.js'),
    'time-rules-editor': () => import('./admin/time_rules_editor_controller.js'),
    'unsaved-changes': () => import('./admin/unsaved_changes_controller.js'),
});
