<?php

require_once __DIR__ . '/argument_context.php';

class NativeReadTestContext extends ArgumentTestContext {
	public bool $failJson = false;
	public function jsonLdData(array $data): string {
		if ($this->failJson) { throw new RuntimeException('Synthetic JSON insertion failure'); }
		return parent::jsonLdData($data);
	}
}
