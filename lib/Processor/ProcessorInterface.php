<?php
namespace Sok\ContentStudio\Processor;

interface ProcessorInterface
{
	/**
	 * @param array $before Snapshot BEFORE
	 * @param array $targets Normalized targets: fields[], properties[], images[], options{}, prompt, text?
	 * @param array $context ['iblock_id'=>int,'element_id'=>int,'name'=>string,'prompt'=>string,'options'=>array]
	 * @return array{after: array, status: string, error?: string}
	 */
	public function process(array $before, array $targets, array $context): array;
}
