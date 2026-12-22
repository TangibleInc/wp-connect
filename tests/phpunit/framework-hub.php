<?php
/** Stands in for tangible/framework's Hub: loaded, and showing or not as a test says. */

namespace tangible\hub;

function is_enabled() {
  return (bool) ( $GLOBALS['connect_test_framework_hub'] ?? false );
}
