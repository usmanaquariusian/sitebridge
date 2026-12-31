# Parse the actual generated GitHub workflow. Never run its deployment steps.
require 'yaml'
file, stage = ARGV
data = YAML.safe_load(File.read(file))
trigger = data['on'] || data[true]
branch = stage == 'staging' ? 'review' : 'main'
abort 'Wrong branch' unless trigger.dig('push', 'branches') == [branch]
job = data.fetch('jobs').fetch('deploy')
abort 'Wrong environment' unless job['environment'] == stage
steps = job.fetch('steps')
if stage == 'staging'
  abort 'Missing opt-in' unless steps.first.dig('env', 'ENABLED') == '${{ vars.SITEBRIDGE_AUTO_STAGING }}'
end
steps.each do |step|
  next unless step['run']
  abort 'Shell syntax error' unless system('bash', '-n', '-c', step['run'])
end
puts "Verified generated #{stage} workflow"
