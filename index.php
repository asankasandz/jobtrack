<?php

// Convenience for XAMPP only: http://localhost/interview-project/ opens the real front door,
// which is public/index.php. (On the live server the web root IS the public/ folder, so
// this file is never reachable there.)
header('Location: public/index.php');
exit;
