<?php

/**
 * cron update keeps "0" values, create/update reject an already wrapped empty command, and run-now runs host jobs
 * without looking up a php container.
 */
class CronFableFixesTest extends CronTestCase {

	/** @var Cron_Command */
	private $command;

	protected function setUp(): void {
		parent::setUp();
		$this->docker_on_path();
		$this->command = new Cron_Command();
	}

	public function test_update_with_only_a_command_of_0_changes_the_command() {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->no_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'command' => '0' ] );
			}
		);
		$this->assertSame( "sh -c '0'", self::cron_rows()[0]['command'] );
	}

	public function test_update_with_only_a_schedule_of_0_validates_it() {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->assert_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'schedule' => '0' ] );
			},
			'Schedule format should be same as Linux cron'
		);
		$this->assertSame( '@daily', self::cron_rows()[0]['schedule'] );
	}

	public function test_update_does_not_drop_a_schedule_of_0_passed_with_other_options() {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->assert_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'command' => 'date', 'schedule' => '0' ] );
			},
			'Schedule format should be same as Linux cron'
		);
		$this->assertSame( [ [ 'site_url' => 'host', 'user' => null, 'command' => "sh -c 'true'", 'schedule' => '@daily' ] ], self::cron_rows() );
	}

	public function test_update_validates_an_empty_site() {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->assert_ee_error(
			function () use ( $id ) {
				$this->command->update( [ (string) $id ], [ 'site' => '', 'schedule' => '@hourly' ] );
			},
			'does not exist'
		);
		$this->assertSame( '@daily', self::cron_rows()[0]['schedule'] );
	}

	public function wrapped_empty_commands() {
		return [
			'sh -c only'           => [ 'sh -c' ],
			'single quotes'        => [ "sh -c ''" ],
			'double quotes'        => [ 'sh -c ""' ],
			'quoted spaces'        => [ "sh -c '   '" ],
			'absolute path'        => [ "/bin/sh -c ''" ],
			'bash'                 => [ "bash -c ''" ],
			'surrounding spaces'   => [ "  sh -c ''  " ],
			'with a name for $0'   => [ "sh -c '' cron-name" ],
			'with arguments'       => [ 'sh -c "" a b' ],
			'adjacent quotes'      => [ "sh -c ''''" ],
			'quotes joined to -c'  => [ "sh -c'' ''" ],
			'redirect after'       => [ "sh -c ''>/dev/null" ],
			'operator after'       => [ "sh -c ''&&true" ],
			'pipe after'           => [ "sh -c \"\"|cat" ],
			'mixed adjacent'       => [ "sh -c ''\"\"" ],
			'quoted blank parts'   => [ "sh -c ' '' '" ],
			'double quoted blank'  => [ "sh -c \" \"\"\"" ],
		];
	}

	/**
	 * @dataProvider wrapped_empty_commands
	 */
	public function test_create_rejects_a_wrapped_empty_command( $command ) {
		$this->assert_ee_error(
			function () use ( $command ) {
				$this->command->create( [ 'host' ], [ 'command' => $command, 'schedule' => '@hourly' ] );
			},
			'The cron command cannot be empty.'
		);
		$this->assertSame( [], self::cron_rows() );
	}

	/**
	 * @dataProvider wrapped_empty_commands
	 */
	public function test_update_rejects_a_wrapped_empty_command( $command ) {
		$id = $this->insert_cron( 'host', "sh -c 'true'", '@daily' );

		$this->assert_ee_error(
			function () use ( $id, $command ) {
				$this->command->update( [ (string) $id ], [ 'command' => $command ] );
			},
			'The cron command cannot be empty.'
		);
		$this->assertSame( "sh -c 'true'", self::cron_rows()[0]['command'] );
	}

	public function wrapped_commands() {
		return [
			'sh -c'        => [ "sh -c 'true'", "sh -c 'true'" ],
			'bash -c'      => [ "bash -c 'echo hi'", "bash -c 'echo hi'" ],
			'quoted 0'     => [ "sh -c '0'", "sh -c '0'" ],
			'name for $0'  => [ "sh -c 'echo ok' cron-name", "sh -c 'echo ok' cron-name" ],
			'concatenated' => [ "sh -c ''echo''", "sh -c ''echo''" ],
			'trailing quotes' => [ "sh -c 'a'''", "sh -c 'a'''" ],
			'quoted redirect' => [ "sh -c 'echo ok>/dev/null'", "sh -c 'echo ok>/dev/null'" ],
			'-c with quotes'  => [ "sh -c'' 'true'", "sh -c'' 'true'" ],
			'escaped quote'   => [ 'sh -c "\\""', 'sh -c "\\""' ],
			'plain 0'      => [ '0', "sh -c '0'" ],
			'mentions sh'  => [ 'wp eval "echo 1"', "sh -c 'wp eval \"echo 1\"'" ],
			// Contains "sh -c", so the wrapper keeps it as is, but it isn't a shell.
			'ends in sh'   => [ 'refresh -c', 'refresh -c' ],
			'flush -c'     => [ '/usr/local/bin/flush -c', '/usr/local/bin/flush -c' ],
			'refresh -c with empty quotes' => [ "refresh -c ''", "refresh -c ''" ],
		];
	}

	/**
	 * @dataProvider wrapped_commands
	 */
	public function test_create_still_accepts_a_command_with_a_payload( $command, $stored ) {
		$this->command->create( [ 'host' ], [ 'command' => $command, 'schedule' => '@hourly' ] );

		$this->assertSame( $stored, self::cron_rows()[0]['command'] );
	}

	/**
	 * CRON-8: run-now no longer resolves a php container for a host job.
	 *
	 * @group CRON-8
	 */
	public function test_run_now_of_a_host_job_runs_only_the_job() {
		$id = $this->insert_cron( 'host', "sh -c 'echo hi'", '@daily', 'www-data' );

		$this->command->run_now( [ (string) $id ] );

		$this->assertSame( [ "sh -c 'echo hi'" ], $this->runner->commands() );
		$this->assertSame( '', $this->stderr() );
	}
}
