<?php
/**
 * Auto-build settings. Copy this file to openai-config.php, fill in the key,
 * and upload openai-config.php next to auto-build.php. openai-config.php is
 * git-ignored: never put the key in the public repository.
 */

// From platform.openai.com → API keys (an OpenAI API account with billing; ChatGPT Plus doesn't include it).
$OPENAI_API_KEY = '';

// Builds stop starting once this many dollars are spent in a month.
$AUTOBUILD_MONTHLY_CAP = 200;

// Only needed if the cron job calls the web address instead of php:
// https://oneinmarriage.com/auto-build.php?token=THIS. Any long random text.
$AUTOBUILD_TOKEN = '';

// Optional. The default is OpenAI's top model; a cheaper one is 'gpt-6.2-sol'.
// $OPENAI_MODEL = 'gpt-6.2-astra';
