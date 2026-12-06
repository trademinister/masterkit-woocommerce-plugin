<?php
/**
 * Сигнатуры Action Scheduler (входит в WooCommerce) для статического анализа.
 *
 * @package MasterKasa
 */

// phpcs:ignoreFile -- заглушки для PHPStan.

/**
 * @param string                $hook
 * @param array<int|string,mixed> $args
 * @param string                $group
 * @param bool                  $unique
 * @param int                   $priority
 * @return int
 */
function as_enqueue_async_action( $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) { return 0; }
/**
 * @param int                   $timestamp
 * @param string                $hook
 * @param array<int|string,mixed> $args
 * @param string                $group
 * @param bool                  $unique
 * @param int                   $priority
 * @return int
 */
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) { return 0; }
/**
 * @param int                   $timestamp
 * @param int                   $interval_in_seconds
 * @param string                $hook
 * @param array<int|string,mixed> $args
 * @param string                $group
 * @param bool                  $unique
 * @param int                   $priority
 * @return int
 */
function as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) { return 0; }
/**
 * @param string                     $hook
 * @param array<int|string,mixed>    $args
 * @param string                     $group
 * @return void
 */
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {}
/**
 * @param string                       $hook
 * @param array<int|string,mixed>|null $args
 * @param string                       $group
 * @return bool
 */
function as_has_scheduled_action( $hook, $args = null, $group = '' ) { return false; }
/**
 * @param array<string,mixed> $args
 * @param string              $return_format
 * @return array<int,mixed>
 */
function as_get_scheduled_actions( $args = array(), $return_format = OBJECT ) { return array(); }
/**
 * @param string                  $hook
 * @param array<int|string,mixed> $args
 * @param string                  $group
 * @return int|null
 */
function as_unschedule_action( $hook, $args = array(), $group = '' ) { return null; }
