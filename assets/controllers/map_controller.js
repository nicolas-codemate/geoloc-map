// assets/controllers/mymap_controller.js

import {Controller} from '@hotwired/stimulus';
import {getComponent} from '@symfony/ux-live-component';
import {OffViewportIndicators} from '../map/off_viewport_indicators.js';
import {applyKeptPopupPlacement, computeFitPaddingForPopups, observePopupSizeChanges, placePopupsWithoutOverlap} from '../map/popup_layout.js';

// Module-level state: tracks popups manually closed by user (click on X button)
// Persists across Live Component re-renders, cleared on page refresh
const userClosedPopups = new Set();

const getMarkersFromMap = (map) => {
  const markers = [];

  // Iterate over each layer on the map
  map.eachLayer(function (layer) {
    // Check if the layer is a marker
    if (layer instanceof L.Marker) {
      markers.push(layer);
    }
  });

  return markers;
}

// Fallback padding for map bounds, used when no popup is open: [horizontal, vertical]
const MAP_BOUNDS_PADDING = [120, 80];

// Leaflet reacts to a wheel turn after a debounce of 40 ms, then one animation frame later
const USER_GESTURE_TO_MOVE_START_MAX_DELAY_MS = 250;

const USER_GESTURE_EVENT_TYPES = ['wheel', 'keydown', 'click', 'dblclick', 'touchstart', 'touchmove'];

export default class extends Controller {

  // define the properties you want to use
  map = null;
  L = null;
  isAutoFollowEnabled = true;
  lastUserGestureAt = -Infinity;
  isProgrammaticMoveInProgress = false;
  isZoomAnimationInProgress = false;
  pendingActionAfterZoomAnimation = null;
  followMaxZoom = null;
  recenterButton = null;
  liveComponent = null;
  pendingFollowAnimationFrame = null;
  offViewportIndicators = null;
  pendingIndicatorsAnimationFrame = null;
  mapContainerListenersAbortController = null;
  positionsRefreshAbortController = null;

  // Bound event handlers (arrow functions preserve 'this' context)
  _boundOnConnect = (event) => this._onConnect(event);
  _boundOnMarkerAfterCreate = (event) => this._onMarkerAfterCreate(event);
  _boundOnInfoWindowAfterCreate = (event) => this._onInfoWindowAfterCreate(event);
  _boundOnMapZoomAnimationStart = () => this._onMapZoomAnimationStart();
  _boundOnMapZoomEnd = () => this._onMapZoomEnd();
  _boundOnMapMoveEnd = () => this._onMapMoveEnd();
  _boundScheduleIndicatorsUpdate = () => this.scheduleOffViewportIndicatorsUpdate();
  _boundOnLiveRenderFinished = () => this._onLiveRenderFinished();
  _boundOnDragOrBoxZoom = () => this._onDragOrBoxZoom();
  _boundOnMapMoveStart = () => this._onMapMoveStart();

  connect() {
    // this.element.addEventListener('ux:map:pre-connect', this._onPreConnect);
    this.element.addEventListener('ux:map:connect', this._boundOnConnect);
    // this.element.addEventListener('ux:map:marker:before-create', this._onMarkerBeforeCreate);
    this.element.addEventListener('ux:map:marker:after-create', this._boundOnMarkerAfterCreate);
    // this.element.addEventListener('ux:map:info-window:before-create', this._onInfoWindowBeforeCreate);
    this.element.addEventListener('ux:map:info-window:after-create', this._boundOnInfoWindowAfterCreate);
    // this.element.addEventListener('ux:map:polygon:before-create', this._onPolygonBeforeCreate);
    // this.element.addEventListener('ux:map:polygon:after-create', this._onPolygonAfterCreate);
    // this.element.addEventListener('ux:map:polyline:before-create', this._onPolylineBeforeCreate);
    // this.element.addEventListener('ux:map:polyline:after-create', this._onPolylineAfterCreate);

    this._listenToLiveRenders();
  }

  disconnect() {
    // You should always remove listeners when the controller is disconnected to avoid side effects
    // this.element.removeEventListener('ux:map:pre-connect', this._onPreConnect);
    this.element.removeEventListener('ux:map:connect', this._boundOnConnect);
    // this.element.removeEventListener('ux:map:marker:before-create', this._onMarkerBeforeCreate);
    this.element.removeEventListener('ux:map:marker:after-create', this._boundOnMarkerAfterCreate);
    // this.element.removeEventListener('ux:map:info-window:before-create', this._onInfoWindowBeforeCreate);
    this.element.removeEventListener('ux:map:info-window:after-create', this._boundOnInfoWindowAfterCreate);
    // this.element.removeEventListener('ux:map:polygon:before-create', this._onPolygonBeforeCreate);
    // this.element.removeEventListener('ux:map:polygon:after-create', this._onPolygonAfterCreate);
    // this.element.removeEventListener('ux:map:polyline:before-create', this._onPolylineBeforeCreate);
    // this.element.removeEventListener('ux:map:polyline:after-create', this._onPolylineAfterCreate);

    if (this.positionsRefreshAbortController) {
      this.positionsRefreshAbortController.abort();
      this.positionsRefreshAbortController = null;
    }
    if (this.liveComponent) {
      this.liveComponent.off('render:finished', this._boundOnLiveRenderFinished);
      this.liveComponent = null;
    }
    if (this.pendingFollowAnimationFrame !== null) {
      cancelAnimationFrame(this.pendingFollowAnimationFrame);
      this.pendingFollowAnimationFrame = null;
    }
    if (this.pendingIndicatorsAnimationFrame !== null) {
      cancelAnimationFrame(this.pendingIndicatorsAnimationFrame);
      this.pendingIndicatorsAnimationFrame = null;
    }
    if (this.offViewportIndicators) {
      this.offViewportIndicators.destroy();
      this.offViewportIndicators = null;
    }
    if (this.map) {
      this.map.off('dragstart boxzoomend', this._boundOnDragOrBoxZoom);
      this.map.off('movestart', this._boundOnMapMoveStart);
      this.map.off('zoomanim', this._boundOnMapZoomAnimationStart);
      this.map.off('zoomend', this._boundOnMapZoomEnd);
      this.map.off('moveend', this._boundOnMapMoveEnd);
      this.map.off('move zoomend resize', this._boundScheduleIndicatorsUpdate);
    }
    this.pendingActionAfterZoomAnimation = null;
    if (this.mapContainerListenersAbortController) {
      this.mapContainerListenersAbortController.abort();
      this.mapContainerListenersAbortController = null;
    }
  }

  async _listenToLiveRenders() {
    const liveRootElement = this.element.closest('[data-controller~="live"]');
    if (!liveRootElement) {
      return;
    }

    let liveComponent;
    try {
      liveComponent = await getComponent(liveRootElement);
    } catch (error) {
      return;
    }

    if (!this.element.isConnected) {
      return;
    }

    this.liveComponent = liveComponent;
    this.liveComponent.on('render:finished', this._boundOnLiveRenderFinished);

    this.positionsRefreshAbortController = new AbortController();
    const { signal } = this.positionsRefreshAbortController;
    if (this.liveComponent.getData('isLoading')) {
      this.refreshPositionsThenScheduleNext(signal);
    } else {
      this.scheduleNextPositionsRefresh(signal);
    }
  }

  // Counted from the end of the previous refresh, so a refresh slower than the interval is never queued behind it
  async refreshPositionsThenScheduleNext(signal) {
    await this.liveComponent.action('refreshMap');
    if (signal.aborted) {
      return;
    }

    this.scheduleNextPositionsRefresh(signal);
  }

  scheduleNextPositionsRefresh(signal) {
    const timeoutId = setTimeout(
      () => this.refreshPositionsThenScheduleNext(signal),
      this.liveComponent.getData('refreshInterval'),
    );
    signal.addEventListener('abort', () => clearTimeout(timeoutId), { once: true });
  }

  _onLiveRenderFinished() {
    if (!this.map) {
      return;
    }

    if (this.pendingFollowAnimationFrame !== null) {
      cancelAnimationFrame(this.pendingFollowAnimationFrame);
    }

    // One frame later, so the Stimulus value callbacks that update the markers have run
    this.pendingFollowAnimationFrame = requestAnimationFrame(() => {
      this.pendingFollowAnimationFrame = null;
      if (this.isAutoFollowEnabled) {
        this.followMarkers({ animate: true });
      } else {
        this.placePopups();
      }
      this.updateRecenterButtonState();
      this.updateOffViewportIndicators();
    });
  }

  scheduleOffViewportIndicatorsUpdate() {
    if (this.pendingIndicatorsAnimationFrame !== null) {
      return;
    }

    this.pendingIndicatorsAnimationFrame = requestAnimationFrame(() => {
      this.pendingIndicatorsAnimationFrame = null;
      this.updateOffViewportIndicators();
    });
  }

  updateOffViewportIndicators() {
    if (!this.offViewportIndicators) {
      return;
    }

    this.offViewportIndicators.update(getMarkersFromMap(this.map));
  }

  centerMapOnMarker(marker) {
    this.disableAutoFollow();
    this.runAfterZoomAnimation(() => {
      this.moveMapProgrammatically(() => this.map.setView(marker.getLatLng(), this.map.getZoom()));
    });
  }

  openPopupsNotClosedByUser(markers) {
    markers.forEach((marker) => {
      const hasPopupToOpen = marker.getPopup() && !marker.isPopupOpen();
      if (hasPopupToOpen && !userClosedPopups.has(marker.options.title)) {
        marker.openPopup();
      }
    });
  }

  followMarkers({ animate }) {
    if (!this.isAutoFollowEnabled || !this.map) {
      return;
    }

    const markers = getMarkersFromMap(this.map);
    if (markers.length === 0) {
      return;
    }

    this.openPopupsNotClosedByUser(markers);

    const bounds = this.L.latLngBounds(markers.map((marker) => marker.getLatLng()));
    const { paddingTopLeft, paddingBottomRight } = computeFitPaddingForPopups(
      this.map,
      markers,
      bounds,
      MAP_BOUNDS_PADDING,
      this.followMaxZoom,
    );
    this.moveMapProgrammatically(() => {
      this.map.fitBounds(bounds, {
        paddingTopLeft,
        paddingBottomRight,
        maxZoom: this.followMaxZoom,
        animate,
      });
    });
  }

  moveMapProgrammatically(moveMap) {
    // Ends a running pan (glide after a drag, previous fit). The moveend it fires is synchronous,
    // so it happens before the listener below is registered.
    this.map.stop();
    this.isProgrammaticMoveInProgress = true;
    // Registered before the move: a fit that does not move the map fires moveend synchronously
    this.map.once('moveend', () => {
      this.isProgrammaticMoveInProgress = false;
      this.placePopups();
    });
    moveMap();
  }

  placePopups() {
    placePopupsWithoutOverlap(this.map, getMarkersFromMap(this.map));
  }

  _recordUserGesture() {
    this.lastUserGestureAt = performance.now();
  }

  // Leaflet fires these only for a real drag or box zoom, possibly long after the press, and ends a box zoom on a release anywhere on the page
  _onDragOrBoxZoom() {
    if (!this.isAutoFollowEnabled) {
      return;
    }

    this.disableAutoFollow();
  }

  _onMapMoveStart() {
    if (!this.isAutoFollowEnabled || this.isProgrammaticMoveInProgress) {
      return;
    }

    const delaySinceUserGestureMs = performance.now() - this.lastUserGestureAt;
    if (delaySinceUserGestureMs <= USER_GESTURE_TO_MOVE_START_MAX_DELAY_MS) {
      this.disableAutoFollow();
    }
  }

  _onMapZoomAnimationStart() {
    this.isZoomAnimationInProgress = true;
  }

  _onMapZoomEnd() {
    this.isZoomAnimationInProgress = false;

    // A programmatic move places the popups on its moveend, which follows this zoomend
    if (this.isProgrammaticMoveInProgress) {
      return;
    }

    this.placePopups();
  }

  // Leaflet drops a move asked during a zoom animation, and map.stop() does not end that animation.
  // The zoomend of the animation is followed by its moveend, which is when the move can start.
  _onMapMoveEnd() {
    if (this.isZoomAnimationInProgress || this.pendingActionAfterZoomAnimation === null) {
      return;
    }

    const pendingAction = this.pendingActionAfterZoomAnimation;
    this.pendingActionAfterZoomAnimation = null;
    pendingAction();
  }

  runAfterZoomAnimation(action) {
    if (!this.isZoomAnimationInProgress) {
      action();
      return;
    }

    this.pendingActionAfterZoomAnimation = action;
  }

  disableAutoFollow() {
    this.isAutoFollowEnabled = false;
    this.updateRecenterButtonState();
  }

  enableAutoFollow() {
    this.isAutoFollowEnabled = true;
    this.followMarkers({ animate: true });
    this.updateRecenterButtonState();
  }

  onRecenterButtonClick() {
    if (this.isAutoFollowEnabled) {
      return;
    }

    this.runAfterZoomAnimation(() => this.enableAutoFollow());
  }

  updateRecenterButtonState() {
    if (!this.recenterButton) {
      return;
    }

    if (this.isAutoFollowEnabled) {
      this.recenterButton.setAttribute('aria-disabled', 'true');
    } else {
      this.recenterButton.removeAttribute('aria-disabled');
    }

    const shouldBeHidden = getMarkersFromMap(this.map).length === 0;
    if (this.recenterButton.hidden === shouldBeHidden) {
      return;
    }

    this.recenterButton.hidden = shouldBeHidden;
    this.scheduleOffViewportIndicatorsUpdate();
  }

  addRecenterControl() {
    const controller = this;
    const RecenterControl = this.L.Control.extend({
      onAdd() {
        const button = controller.L.DomUtil.create('button', 'map-recenter-button');
        button.type = 'button';
        button.textContent = 'Recentrer';
        button.title = 'Recentrer la carte sur tous les objets';
        button.setAttribute('aria-label', 'Recentrer la carte sur tous les objets');
        button.hidden = true;
        controller.L.DomEvent.disableClickPropagation(button);
        button.addEventListener('click', () => controller.onRecenterButtonClick());
        controller.recenterButton = button;

        return button;
      },
    });

    new RecenterControl({ position: 'bottomright' }).addTo(this.map);
  }

  /**
   * This event is triggered when the map is not created yet
   * You can use this event to configure the map before it is created
   */
  _onPreConnect(event) {
    // console.log(event.detail.options);
  }

  /**
   * This event is triggered when the map and all its elements (markers, info windows, ...) are created.
   * The instances depend on the renderer you are using.
   */
  _onConnect(event) {
    this.map = event.detail.map;
    this.L = event.detail.L;
    this.followMaxZoom = this.map.getZoom();

    this.map.on('dragstart boxzoomend', this._boundOnDragOrBoxZoom);
    this.map.on('movestart', this._boundOnMapMoveStart);
    this.map.on('zoomanim', this._boundOnMapZoomAnimationStart);
    this.map.on('zoomend', this._boundOnMapZoomEnd);
    this.map.on('moveend', this._boundOnMapMoveEnd);
    this.map.on('move zoomend resize', this._boundScheduleIndicatorsUpdate);

    this.mapContainerListenersAbortController = new AbortController();
    const { signal } = this.mapContainerListenersAbortController;
    const mapContainer = this.map.getContainer();
    USER_GESTURE_EVENT_TYPES.forEach((eventType) => {
      mapContainer.addEventListener(eventType, () => this._recordUserGesture(), { capture: true, passive: true, signal });
    });

    this.offViewportIndicators = new OffViewportIndicators(this.map, (marker) => this.centerMapOnMarker(marker));
    this.addRecenterControl();
    this.followMarkers({ animate: false });
    this.updateRecenterButtonState();
    this.updateOffViewportIndicators();
  }

  /**
   * This event is triggered before creating a marker.
   * You can use this event to fine-tune it before its creation.
   */
  _onMarkerBeforeCreate(event) {
    // console.log(event.detail.definition);

    // { title: 'Paris', position: { lat: 48.8566, lng: 2.3522 }, ... }

    // Example: uppercase the marker title
    // event.detail.definition.title = event.detail.definition.title.toUpperCase();
  }

  /**
   * This event is triggered after creating a marker.
   * You can access the created marker instance, which depends on the renderer you are using.
   */
  _onMarkerAfterCreate(event) {
    const marker = event.detail.marker;
    const markerId = marker.options.title;

    // When user clicks on marker, they want to see the popup again
    marker.on('click', () => {
      userClosedPopups.delete(markerId);
      if (this.map) {
        this.placePopups();
      }
    });

    let stopObservingPopupSize = null;

    // Attach close button listener when popup opens to track manual closure
    marker.on('popupopen', () => {
      stopObservingPopupSize?.();
      stopObservingPopupSize = observePopupSizeChanges(marker.getPopup());
      const closeButton = marker.getPopup()?.getElement()?.querySelector('.leaflet-popup-close-button');
      if (closeButton) {
        closeButton.setAttribute('aria-label', 'Fermer');
        closeButton.onclick = () => {
          userClosedPopups.add(markerId);
        };
      }
    });

    marker.on('popupclose', () => {
      stopObservingPopupSize?.();
      stopObservingPopupSize = null;
    });

    // Before the map is connected, followMarkers() opens the popups
    if (!this.map) {
      return;
    }

    this.openPopupsNotClosedByUser([marker]);
    applyKeptPopupPlacement(marker);
  }

  /**
   * This event is triggered before creating an info window.
   * You can use this event to fine-tune the info window before its creation.
   */
  _onInfoWindowBeforeCreate(event) {
    // console.log(event.detail.definition);
    // { headerContent: 'Paris', content: 'The capital of France', ... }
  }

  /**
   * This event is triggered after creating an info window.
   * You can access the created info window instance, which depends on the renderer you are using.
   */
  _onInfoWindowAfterCreate(event) {
    const popup = event.detail.infoWindow;
    // Set options to prevent auto-closing
    if (popup) {
      popup.options.autoClose = false;
      popup.options.closeOnClick = false;
      popup.options.autoPan = false;
    }

  }

  /**
   * This event is triggered before creating a polygon.
   * You can use this event to fine-tune it before its creation.
   */
  _onPolygonBeforeCreate(event) {
    // console.log(event.detail.definition);
    // { title: 'My polygon', points: [ { lat: 48.8566, lng: 2.3522 }, { lat: 45.7640, lng: 4.8357 }, { lat: 43.2965, lng: 5.3698 }, ... ], ... }
  }

  /**
   * This event is triggered after creating a polygon.
   * You can access the created polygon instance, which depends on the renderer you are using.
   */
  _onPolygonAfterCreate(event) {
    // The polygon instance
    // console.log(event.detail.polygon);
  }

  /**
   * This event is triggered before creating a polyline.
   * You can use this event to fine-tune it before its creation.
   */
  _onPolylineBeforeCreate(event) {
    // console.log(event.detail.definition);
    // { title: 'My polyline', points: [ { lat: 48.8566, lng: 2.3522 }, { lat: 45.7640, lng: 4.8357 }, { lat: 43.2965, lng: 5.3698 }, ... ], ... }
  }

  /**
   * This event is triggered after creating a polyline.
   * You can access the created polyline instance, which depends on the renderer you are using.
   */
  _onPolylineAfterCreate(event) {
    // The polyline instance
    // console.log(event.detail.polyline);
  }
}


