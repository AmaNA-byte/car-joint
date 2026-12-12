/* Runs before model-viewer loads. The 3D cars are compressed with meshopt (EXT_meshopt_compression),
   so model-viewer needs this decoder; it is served from our own site, not a CDN. */
(function () {
    var here = document.currentScript && document.currentScript.src;
    self.ModelViewerElement = self.ModelViewerElement || {};
    self.ModelViewerElement.meshoptDecoderLocation = new URL('vendor/meshopt_decoder-1.3.0.js', here || location.href).href;
})();
