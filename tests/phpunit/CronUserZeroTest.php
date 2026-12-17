<?php

/**
 * CRON-19: `--user=0` (uid 0) is stored, updated, written to the scheduler config and used by run-now.
 */
class CronUserZeroTest extends CronTestCase {

	/** @var Cron_Command */
	private $command;

	protected function setUp(): void {
		parent::setUp();
		$this->docker_on_path();
		$this->command = new Cron_Command();
		$this->add_site( 'a.test' );
	}

	public function test_create_stores_and_renders_user_zero() {
		$this->command->create( [ 'a.test' ], [ 'command' => 'id', 'schedule' => '@daily', 'user' => '0' ] );

		$this->assertSame( '0', self::cron_rows()[0]['user'] );
		$jobs = self::jobs( file_get_contents( $this->config_file ) );
		$this->assertSame( '0', $jobs[0]['values']['user'] ?? null );
	}

	public function test_update_accepts_user_zero_alone_and_with_other_options() {
		$id = $this->insert_cron( 'a.test', "sh -c 'id'", '@daily', 'www-data' );

		$this->no_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'user' => '0' ] );
			}
		);
		$this->assertSame( '0', self::cron_rows()[0]['user'] );

		$other = $this->insert_cron( 'a.test', "sh -c 'id'", '@daily', 'www-data' );
		$this->no_ee_error(
			function () use ( $other ) {
				$this->command->update( [ (string) $other ], [ 'schedule' => '@hourly', 'user' => '0' ] );
			}
		);
		$this->assertSame( '0', self::cron_rows()[1]['user'] );
		$this->assertSame( '@hourly', self::cron_rows()[1]['schedule'] );
	}

	public function test_update_of_another_field_keeps_user_zero() {
		$id = $this->insert_cron( 'a.test', "sh -c 'id'", '@daily', '0' );

		$this->command->update( [ (string) $id ], [ 'schedule' => '@hourly' ] );

		$this->assertSame( '0', self::cron_rows()[0]['user'] );
		$this->assertSame( '0', self::jobs( file_get_contents( $this->config_file ) )[0]['values']['user'] ?? null );
	}

	public function test_moving_a_user_zero_job_to_host_drops_the_user() {
		$id = $this->insert_cron( 'a.test', "sh -c 'id'", '@daily', '0' );

		$this->command->update( [ (string) $id ], [ 'site' => 'host' ] );

		$this->assertNull( self::cron_rows()[0]['user'] );
		$this->assertStringContainsString( 'dropping user 0', $this->stderr() );
	}

	public function test_run_now_uses_user_zero() {
		$id = $this->insert_cron( 'a.test', "sh -c 'id'", '@daily', '0' );

		$this->command->run_now( [ (string) $id ] );

		$this->assertSame( [ "docker exec --user=0 atest-php-1 sh -c 'id'" ], $this->runner->matching( '/^docker exec/' ) );
	}

	public function test_host_jobs_and_named_users_render_as_before() {
		$this->insert_cron( 'host', "sh -c 'date'", '@daily' );
		$this->insert_cron( 'a.test', "sh -c 'id'", '@daily', 'www-data' );

		EE\Cron\Utils\update_cron_config();

		$jobs = self::jobs( file_get_contents( $this->config_file ) );
		$this->assertArrayNotHasKey( 'user', $jobs[0]['values'] );
		$this->assertSame( 'www-data', $jobs[1]['values']['user'] );
	}
}
